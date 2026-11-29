<?php

namespace App\Services;

use App\DTO\InvoiceStatusDecision;
use App\Enums\CustomerType;
use App\Enums\InvoiceType;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Jooyeshgar\Moadian\Facades\Moadian;
use Jooyeshgar\Moadian\Invoice as MoadianInvoice;
use Jooyeshgar\Moadian\InvoiceHeader;
use Jooyeshgar\Moadian\InvoiceItem;
use Jooyeshgar\Moadian\Payment;

class MoadianService
{
    private string $moadian_username;

    private string $taxID;

    private InvoiceHeader $header;

    private Invoice $invoice;

    public MoadianInvoice $moadianInvoice;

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

    /** A pending submission older than this is treated as abandoned and may be retried. */
    private const PENDING_SUBMISSION_MINUTES = 10;

    /**
     * The remote call never runs inside a transaction: the invoice row and history locks are held only
     * while validating and reserving the submission, and again while recording its result.
     */
    public function sendInvoice(Invoice $invoice): bool
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        // Reserve the submission. The pending UNKNOWN history marks the invoice as sent, so it cannot be
        // edited, deleted or reversed, nor submitted concurrently, even if recording the result fails.
        [$invoice, $history] = DB::transaction(function () use ($invoice) {
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id)->loadLockedMoadianHistories();
            app(FiscalYearMutationGuard::class)->ensureOpen($invoice);
            $decision = $this->validateSendMoadian($invoice);
            if ($decision->hasErrors()) {
                throw ValidationException::withMessages(['invoice' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
            }

            return [$invoice, $invoice->moadianHistories()->create(['data' => ['status' => 'UNKNOWN', 'pending' => true]])];
        });

        [$success, $info, $taxId] = $this->submitInvoice($invoice);

        DB::transaction(function () use ($invoice, $history, $info, $taxId) {
            Invoice::lockForUpdate()->findOrFail($invoice->id);
            $history->update(['data' => $info]);
            // The tax ID only exists once the payload header was built.
            if ($taxId !== null) {
                $invoice->update(['taxID' => $taxId]);
            }
        });

        return $success;
    }

    /**
     * Any failure, including building the payload, is recorded as FAILED so the pending reservation
     * never leaves an invoice marked as sent when nothing reached Moadian.
     *
     * @return array{0: bool, 1: array, 2: ?string} success, result data, and the tax ID (null if the header was never built)
     */
    private function submitInvoice(Invoice $invoice): array
    {
        $taxId = null;

        try {
            $company = FiscalYear::with('company')->findOrFail($invoice->fiscal_year_id)->company;

            $this->moadian_username = $company->moadian_username;
            $this->taxID = $company->tax_id;

            $this->moadianData($invoice);
            $taxId = $this->header->taxid;

            $privateKey = $company->decryptedPrivateKey();
            $certificate = $company->decryptedCertificate();

            $info = Moadian::for($privateKey, $certificate, $this->moadian_username)->sendInvoice($this->moadianInvoice);
            $info = $info->getBody();

            return [true, $info['result'][0] ?? $info, $taxId];
        } catch (\Throwable $e) {
            return [false, ['status' => 'FAILED', 'error' => $e->getMessage()], $taxId];
        }
    }

    public function validateSendMoadian(Invoice $invoice): InvoiceStatusDecision
    {
        $decision = new InvoiceStatusDecision;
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

        $pendingSince = now()->subMinutes(self::PENDING_SUBMISSION_MINUTES);
        if ($invoice->moadianHistories->contains(fn ($history) => ($history->data['pending'] ?? false) === true && $history->created_at > $pendingSince)) {
            $decision->addMessage('error', __('A submission of this invoice to Moadian is already in progress.'));
        }

        $hasMoadianSuccess = $invoice->hasMoadianSuccess();

        if ($hasMoadianSuccess) {
            $decision->addMessage('error', __('Cannot send an invoice to moadian that already has successful status from moadian.'));
        }

        if ($invoice->invoice_type === InvoiceType::VOID) {
            if (! $invoice->voidedInvoice?->hasMoadianSuccess()) {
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

    public function moadianStatus(string $referenceNumber, Invoice $invoice): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        // Inquire first, outside any transaction; only recording the result takes the invoice lock.
        $statusData = $this->inquireMoadianStatus($referenceNumber, $invoice);

        return DB::transaction(function () use ($statusData, $invoice) {
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

            $invoice->moadianHistories()->create(['data' => $statusData]);

            return $statusData;
        });
    }

    private function inquireMoadianStatus(string $referenceNumber, Invoice $invoice): array
    {
        $company = FiscalYear::with('company')->findOrFail($invoice->fiscal_year_id)->company;
        $client = $this->clientFor($company);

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

        return $statusData;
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
