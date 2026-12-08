<?php

namespace App\Services;

use App\DTO\InvoiceStatusDecision;
use App\Enums\CustomerType;
use App\Enums\InvoiceType;
use App\Enums\MoadianStatus;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Jooyeshgar\Moadian\Facades\Moadian;
use Jooyeshgar\Moadian\Invoice as MoadianInvoice;
use Jooyeshgar\Moadian\InvoiceHeader;
use Jooyeshgar\Moadian\InvoiceItem;
use Jooyeshgar\Moadian\Payment;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;

class MoadianService
{
    // The tax ID allocates ten hexadecimal digits to the invoice serial.
    private const MAX_INVOICE_SERIAL = 0xFFFFFFFFFF;

    private string $moadian_username;

    private string $taxID;

    private InvoiceHeader $header;

    private Invoice $invoice;

    public MoadianInvoice $moadianInvoice;

    public static function invoiceSerialError(int|float|string $number): ?string
    {
        if (preg_match('/^\d+(?:\.0{1,2})?$/D', (string) $number)
            && $number >= 1 && $number <= self::MAX_INVOICE_SERIAL) {
            return null;
        }

        return __('Enter a whole invoice number between 1 and :max for Moadian.', [
            'max' => localizeNumber((string) self::MAX_INVOICE_SERIAL),
        ]);
    }

    public function testConnection(string $username, string $taxId, string $privateKey, string $certificate): bool
    {
        $client = Moadian::for($privateKey, $certificate, $username);

        return $client->getServerInfo()->isSuccessful() && $client->getEconomicCodeInformation($taxId)->isSuccessful();
    }

    private function clientFor(Company $company): \Jooyeshgar\Moadian\Moadian
    {
        $privateKey = $company->decryptedPrivateKey();
        $certificate = $company->decryptedCertificate();

        if (! $company->moadian_username || ! $privateKey || ! $certificate) {
            throw ValidationException::withMessages([
                'moadian' => __('Configure the Moadian username, certificate and private key before checking the connection or invoice status.'),
            ]);
        }

        return Moadian::for($privateKey, $certificate, $company->moadian_username);
    }

    public function sendInvoice(Invoice $invoice): bool
    {
        $history = null;
        if ($invoice->invoice_type->isVoid()) {
            [$invoice, $history, $privateKey, $certificate] = DB::transaction(function () use ($invoice) {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                [$privateKey, $certificate] = $this->prepareSubmission($invoice);

                // Reserve the payload before the network call.
                // An interrupted invoice POST stays pending and can be resolved later by its tax ID.
                $history = $invoice->moadianHistories()->create(['data' => [
                    'status' => MoadianStatus::UNKNOWN->value,
                    'taxID' => $this->header->taxid,
                    'submissionPending' => true,
                ]]);
                $invoice->update(['taxID' => $this->header->taxid]);

                return [$invoice, $history, $privateKey, $certificate];
            }, 5);
        } else {
            [$privateKey, $certificate] = $this->prepareSubmission($invoice);
        }

        $info = [];
        $sentInvoiceToMoadianWithSuccess = true;

        try {
            $info = Moadian::for($privateKey, $certificate, $this->moadian_username)->sendInvoice($this->moadianInvoice);
            $info = $info->getBody();
            $info = $info['result'][0] ?? $info;
        } catch (\Exception $e) {
            if ($history !== null && $this->isBeforeInvoiceDispatch($e)) {
                $history->update(['data' => [
                    'status' => MoadianStatus::FAILED->value,
                    'taxID' => $this->header->taxid,
                    'error' => $e->getMessage(),
                ]]);

                throw ValidationException::withMessages([
                    'invoice' => __('The Moadian submission could not start. No invoice was sent; you can edit it or retry.'),
                ]);
            }

            if ($history !== null && $e instanceof TransferException && ! $e instanceof ClientException) {
                $history->update(['data' => array_merge($history->data, [
                    'status' => MoadianStatus::UNKNOWN->value,
                    'error' => $e->getMessage(),
                ])]);

                throw ValidationException::withMessages([
                    'invoice' => __('The Moadian submission result is unknown. Check the submission history.'),
                ]);
            }

            $sentInvoiceToMoadianWithSuccess = false;
            $info = ['status' => 'FAILED', 'error' => $e->getMessage()];
        }

        if ($history !== null) {
            $info = is_array($info) ? $info : [];
            $status = $info['status'] ?? null;
            $status = is_string($status) ? MoadianStatus::fromData($status) : null;
            $status ??= MoadianStatus::UNKNOWN;
            $info['status'] = $status->value;

            if ($status === MoadianStatus::UNKNOWN) {
                $info['taxID'] = $history->data['taxID'] ?? $this->header->taxid;
                $info['submissionPending'] = true;
            } else {
                unset($info['submissionPending']);
            }

            $history->update(['data' => $info]);
        } else {
            $invoice->moadianHistories()->create(['data' => $info]);
            $invoice->update(['taxID' => $this->header->taxid]);
        }

        return $sentInvoiceToMoadianWithSuccess;
    }

    /** @return array{?string, ?string} */
    private function prepareSubmission(Invoice $invoice): array
    {
        $fiscalYear = app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        if ($invoice->isSentToMoadian()) {
            throw ValidationException::withMessages(['invoice' => __('This invoice has already been sent to Moadian and cannot be sent again.')]);
        }

        if ($invoice->invoice_type->isVoid() && ($message = self::invoiceSerialError($invoice->number)) !== null) {
            throw ValidationException::withMessages(['invoice_number' => $message]);
        }

        $company = $fiscalYear->company;
        $this->moadian_username = $company->moadian_username;
        $this->taxID = $company->tax_id;
        $this->moadianData($invoice);

        return [$company->decryptedPrivateKey(), $company->decryptedCertificate()];
    }

    public function validateSendMoadian(Invoice $invoice): InvoiceStatusDecision
    {
        $decision = new InvoiceStatusDecision;
        if ($invoice->isSentToMoadian()) {
            $decision->addMessage('error', __('This invoice has already been sent to Moadian and cannot be sent again.'));

            return $decision;
        }

        $customer = $invoice->customer;

        if ($customer?->type === CustomerType::LEGAL_ENTITY && blank($customer->ecnmcs_code)) {
            throw ValidationException::withMessages([
                'ecnmcs_code' => __('validation.required', ['attribute' => __('Economic code')]),
            ]);
        }

        if (! $invoice->status->isApprovedOrSettled()) {
            $decision->addMessage('error', __('Cannot send an unapproved invoice to moadian.'));
        }

        if (! in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_SELL, InvoiceType::VOID])) {
            $decision->addMessage('error', __('Cannot send a buy or return buy invoice to moadian.'));
        }

        $fiscalYear = FiscalYear::with('company')->findOrFail($invoice->fiscal_year_id);
        $company = $fiscalYear->company;

        if (! $company || ! $company->moadian_username || ! $company->tax_id || ! $company->decryptedPrivateKey() || ! $company->decryptedCertificate()) {
            $decision->addMessage('error', __('Moadian credentials are not fully configured. Please set the username, tax ID, certificate and private key in company settings.'));
        }

        if ($invoice->invoice_type === InvoiceType::VOID) {
            if (($message = self::invoiceSerialError($invoice->number)) !== null) {
                $decision->addMessage('error', $message);
            }

            $originalInvoice = $invoice->voidedInvoice;
            $originalHasMoadianSuccess = $originalInvoice?->moadianHistories->contains(function ($history) {
                $data = $history->data;

                return strtoupper($data['status'] ?? '') === 'SUCCESS';
            }) ?? false;

            if (! $originalHasMoadianSuccess) {
                $decision->addMessage('error', __('The original invoice must be sent successfully to Moadian before sending its void invoice.'));
            }
        }

        foreach ($invoice->items as $item) {
            if (! $item->itemable->sstid) {
                $decision->addMessage('error', __('All invoice items must have a valid SSTID.'));
            }
        }

        return $decision;
    }

    public function moadianStatus(?string $referenceNumber, Invoice $invoice): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        $fiscalYear = FiscalYear::with('company')->findOrFail($invoice->fiscal_year_id);
        $company = $fiscalYear->company;
        $client = $this->clientFor($company);

        $pendingHistory = $invoice->pendingMoadianHistory();
        if ($pendingHistory !== null) {
            return $this->resolvePendingSubmission($client, $pendingHistory, $invoice->taxID);
        }

        if (blank($referenceNumber)) {
            return ['status' => MoadianStatus::UNKNOWN->value, 'pending' => true];
        }

        try {
            $response = $client->inquiryByReferenceNumbers($referenceNumber);
            $statusData = $response->getBody()[0] ?? [];

            if (! $response->isSuccessful() || empty($statusData['status'])) {
                throw new \RuntimeException('Invalid Moadian status response.');
            }
        } catch (\Exception $e) {
            $statusData = ['status' => 'FAILED', 'error' => $e->getMessage()];
        }

        $statusData['referenceNumber'] = $referenceNumber;

        $invoice->moadianHistories()->create(['data' => $statusData]);

        return $statusData;
    }

    private function resolvePendingSubmission(\Jooyeshgar\Moadian\Moadian $client, MoadianHistory $history, ?string $invoiceTaxID): array
    {
        $taxID = $history->data['taxID'] ?? $invoiceTaxID;

        if (blank($taxID)) {
            return ['status' => MoadianStatus::UNKNOWN->value, 'pending' => true];
        }

        try {
            $response = $client->inquiryInvoiceStatus($taxID);
            $statusData = $response->isSuccessful()
                ? $this->firstInquiryResult($response->getBody())
                : [];
        } catch (\Exception) {
            $statusData = [];
        }

        $status = is_string($statusData['status'] ?? null)
            ? MoadianStatus::fromData($statusData['status'])
            : null;

        if (! in_array($status, [MoadianStatus::SUCCESS, MoadianStatus::FAILED], true)) {
            return ['status' => MoadianStatus::UNKNOWN->value, 'pending' => true, 'taxID' => $taxID];
        }

        $statusData['status'] = $status->value;
        $statusData['taxID'] = $taxID;
        unset($statusData['submissionPending']);

        // Resolve the reservation itself so a stale UNKNOWN row cannot keep the
        // invoice locked after Moadian has returned a definitive result.
        $history->update(['data' => $statusData]);

        return $statusData + ['resolved' => true];
    }

    private function firstInquiryResult(mixed $body): array
    {
        if (! is_array($body)) {
            return [];
        }

        $result = $body['result'] ?? $body;

        if (! is_array($result)) {
            return [];
        }

        if (array_is_list($result)) {
            $result = $result[0] ?? [];
        }

        if (! is_array($result)) {
            return [];
        }

        if (! isset($result['status']) && is_array($result['data'] ?? null)) {
            $result = $result['data'][0] ?? $result['data'];
        }

        return is_array($result) ? $result : [];
    }

    private function isBeforeInvoiceDispatch(\Exception $exception): bool
    {
        if (! $exception instanceof RequestExceptionInterface && ! $exception instanceof NetworkExceptionInterface) {
            return false;
        }

        $request = $exception->getRequest();
        $path = rtrim($request->getUri()->getPath(), '/');

        return $request->getMethod() !== 'POST' || basename($path) !== 'invoice';
    }

    private function moadianData(Invoice $invoice): void
    {
        $this->invoice = $invoice;

        $this->header = $this->moadianHeader();
        $this->moadianInvoice = new MoadianInvoice($this->header);

        $this->moadianInvoiceItems();
        $this->moadianInvoicePayments();
    }

    private function voidInvoice(): bool
    {
        if (! $this->invoice->returned_invoice_id) {
            return false;
        }

        $refInvoice = Invoice::with('items')->find($this->invoice->returned_invoice_id);

        if (! $refInvoice || $this->invoice->items->isEmpty()) {
            return false;
        }

        $refQuantities = $refInvoice->items->groupBy(fn ($item) => $item->itemable_type.'_'.$item->itemable_id)->map->sum('quantity');
        $currentQuantities = $this->invoice->items->groupBy(fn ($item) => $item->itemable_type.'_'.$item->itemable_id)->map->sum('quantity');

        return $refQuantities->toArray() == $currentQuantities->toArray();
    }

    private function moadianHeader(): InvoiceHeader
    {
        $timestamp = Carbon::parse($this->invoice->date)->timestamp * 1000;

        $header = new InvoiceHeader($this->moadian_username);
        $header->setTaxID(Carbon::parse($this->invoice->date), $this->invoice->number);

        if ($this->invoice->invoice_type === InvoiceType::SELL) {
            $header->ins = 1;
            $header->inty = match ($this->invoice->customer->type) {
                CustomerType::INDIVIDUAL => filled($this->invoice->customer->ecnmcs_code) ? 1 : 2,
                CustomerType::LEGAL_ENTITY => 1,
                CustomerType::CIVIL_PARTNERSHIP => null,
                CustomerType::FOREIGN_NATIONAL => null,
            };
        } elseif ($this->invoice->invoice_type === InvoiceType::RETURN_SELL) {
            $isVoid = $this->voidInvoice();
            $refInvoice = Invoice::find($this->invoice->returned_invoice_id);

            $header->irtaxid = $refInvoice->taxID;
            $header->ins = $isVoid ? 3 : 4;
        } elseif ($this->invoice->invoice_type === InvoiceType::VOID) {
            $refInvoice = Invoice::find($this->invoice->returned_invoice_id);

            $header->irtaxid = $refInvoice?->taxID;
            $header->ins = 3;
        }

        $header->indatim = $timestamp;
        $header->indati2m = $timestamp;
        $header->inp = 1;
        $header->tins = $this->taxID;
        $header->tob = match ($this->invoice->customer->type) {
            CustomerType::INDIVIDUAL => 1,
            CustomerType::LEGAL_ENTITY => 2,
            CustomerType::CIVIL_PARTNERSHIP => 3,
            CustomerType::FOREIGN_NATIONAL => 4,
        };
        $header->bid = blank($this->invoice->customer->personal_code) ? null : $this->invoice->customer->personal_code;
        $header->tinb = blank($this->invoice->customer->ecnmcs_code) ? null : $this->invoice->customer->ecnmcs_code;
        $header->bpc = blank($this->invoice->customer->postal_code) ? null : $this->invoice->customer->postal_code;

        $amount = $this->invoice->amount;
        $discount = $this->invoice->items->sum('discount');
        $header->tprdis = $amount + $discount - $this->invoice->vat;
        $header->tdis = $discount;
        $header->tadis = $amount - $this->invoice->vat;
        $header->tvam = $this->invoice->vat;
        $header->todam = 0;
        $header->tbill = $amount;
        $header->setm = 1;
        $header->cap = $amount;

        return $header;
    }

    private function moadianInvoiceItems(): void
    {
        foreach ($this->invoice->items as $item) {
            $amountAfterDiscount = $item->unit_price * $item->quantity - $item->discount;

            $body = new InvoiceItem;
            $body->sstid = $item->itemable->sstid;
            $body->sstt = $item->itemable->name;
            $body->am = $item->quantity;
            $body->fee = $item->unit_price;
            $body->prdis = $item->unit_price * $item->quantity;
            $body->dis = $item->discount;
            $body->adis = $amountAfterDiscount;
            $body->vra = $amountAfterDiscount > 0 ? ($item->vat / ($amountAfterDiscount)) * 100 : 0.0;
            $body->vam = $item->vat;
            $body->tsstam = $item->amount;
            $this->moadianInvoice->addItem($body);
        }
    }

    private function moadianInvoicePayments(): void
    {
        foreach ($this->invoice->payments as $payment) {
            $moadianInvoicePayment = new Payment;
            $moadianInvoicePayment->trn = $payment->reference_number;
            $moadianInvoicePayment->pdt = Carbon::parse($payment->date)->timestamp * 1000;
            $this->moadianInvoice->addPayment($moadianInvoicePayment);
        }
    }
}
