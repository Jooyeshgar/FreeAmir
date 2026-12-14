<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Scopes\FiscalYearScope;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class FiscalYearTransferService
{
    public static function transferDocument(Document $document, int $targetFiscalYearId, User $user, ?array $transactionIds = null, bool $removeFromSource = false, bool $transferAttachments = false): array
    {
        $document->load(['documentable', 'transactions.subject']);

        $fiscalYearErrors = self::_validateTransferFiscalYears((int) $document->fiscal_year_id, $targetFiscalYearId);
        if ($fiscalYearErrors) {
            return ['success' => false, 'errors' => $fiscalYearErrors];
        }

        if ($document->documentable_type || $document->documentable_id) {
            return [
                'success' => false,
                'errors' => [__('This document is linked to :type and cannot be transferred on its own. Transfer the :type instead.', [
                    'type' => __(class_basename($document->documentable_type)),
                ])],
            ];
        }

        $copiedPaths = [];
        try {
            return DB::transaction(function () use ($document, $targetFiscalYearId, $user, $transactionIds, $removeFromSource, $transferAttachments, &$copiedPaths) {
                $document = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
                $transactions = $document->transactions()->with('subject')->lockForUpdate()->get();
                $selected = $transactionIds === null ? $transactions : $transactions->whereIn('id', $transactionIds);
                if ($selected->isEmpty() || ($transactionIds !== null && $selected->count() !== count(array_unique($transactionIds))) || $selected->contains(fn ($transaction) => ! $transaction->subject)) {
                    throw ValidationException::withMessages(['transaction_ids' => __('Select valid entries from this document.')]);
                }

                $document->setRelation('transactions', $selected);
                $newDoc = self::_transferDocumentOnly($document, $targetFiscalYearId, $user, unapproved: true);

                if ($transferAttachments) {
                    foreach ($document->documentFiles as $file) {
                        $copy = app(DocumentFileService::class)->copyToDocument($file, $newDoc, $user);
                        $copiedPaths[] = $copy->path;
                    }
                }

                $sourceDeleted = false;
                if ($removeFromSource) {
                    app(ActivityLogService::class)->deleteModels($document->transactions()->whereIn('id', $selected->modelKeys())->getQuery());
                    if (! $document->transactions()->exists()) {
                        DocumentService::deleteDocument($document->id);
                        $sourceDeleted = true;
                    } elseif ($document->approved_at && $document->transactions()->sum('value') != 0) {
                        DocumentService::changeDocumentStatus($document, $user, 'unapproved');
                    }
                }

                return ['success' => true, 'document' => $newDoc, 'source_deleted' => $sourceDeleted];
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($copiedPaths);
            throw $exception;
        }
    }

    public static function transferInvoice(Invoice $invoice, int $targetFiscalYearId, User $user, bool $transferDependencies = false): array
    {
        self::_loadInvoiceTransferRelations($invoice);

        $fiscalYearErrors = self::_validateTransferFiscalYears((int) $invoice->fiscal_year_id, $targetFiscalYearId);
        if ($fiscalYearErrors) {
            return ['success' => false, 'errors' => $fiscalYearErrors];
        }

        try {
            return DB::transaction(function () use ($invoice, $targetFiscalYearId, $user, $transferDependencies) {
                $target = FiscalYear::whereKey($targetFiscalYearId)->lockForUpdate()->firstOrFail();
                app(FiscalYearMutationGuard::class)->ensureOpen($target);

                $alreadyTransferred = Invoice::withoutGlobalScope(FiscalYearScope::class)
                    ->where('fiscal_year_id', $targetFiscalYearId)
                    ->where('transferred_from_invoice_id', $invoice->id)
                    ->exists();

                if ($alreadyTransferred) {
                    return [
                        'success' => false,
                        'errors' => [__('Invoice #:number has already been transferred to the target fiscal year.', ['number' => $invoice->number])],
                    ];
                }

                $legacyTransferError = self::_legacyInvoiceTransferError($invoice, $targetFiscalYearId);
                if ($legacyTransferError !== null) {
                    return ['success' => false, 'errors' => [$legacyTransferError]];
                }

                return self::_executeInvoiceChainTransfer($invoice, $targetFiscalYearId, $user, $transferDependencies);
            });
        } catch (ValidationException $exception) {
            return ['success' => false, 'errors' => array_merge(...array_values($exception->errors()))];
        }
    }

    private static function _legacyInvoiceTransferError(Invoice $source, int $targetFiscalYearId): ?string
    {
        $untrackedInvoices = Invoice::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $targetFiscalYearId)
            ->where('invoice_type', self::_invoiceTypeValue($source->invoice_type))
            ->whereNull('transferred_from_invoice_id');

        if ($source->isSentToMoadian() && filled($source->taxID)) {
            if ((clone $untrackedInvoices)->where('taxID', $source->taxID)->exists()) {
                return __('Invoice #:number has already been transferred to the target fiscal year.', ['number' => $source->number]);
            }

            $untrackedInvoices->where(fn ($query) => $query->whereNull('taxID')->orWhere('taxID', ''));
        }

        // Legacy copies could be renumbered. Compare fields copied across years without assuming they identify the same invoice.
        $candidate = $untrackedInvoices
            ->whereDate('date', $source->date->toDateString())
            ->where('amount', $source->amount)
            ->where('vat', $source->vat)
            ->where('subtraction', $source->subtraction);

        $sourceCustomerName = self::_withActiveFiscalYear($source->fiscal_year_id, fn () => $source->customer?->name);
        if ($sourceCustomerName === null) {
            $candidate->whereNull('customer_id');
        } else {
            $candidate->whereHas('customer', fn ($query) => $query->withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $targetFiscalYearId)
                ->where('name', $sourceCustomerName));
        }

        $candidateNumber = $candidate->orderBy('id')->value('number');

        return $candidateNumber === null ? null : __('Invoice #:source may already exist as invoice #:target in the target fiscal year. Compare the invoices and their payments before retrying.', [
            'source' => $source->number,
            'target' => $candidateNumber,
        ]);
    }

    /**
     * Validate both ends of a transfer before opening a transaction.
     * Fiscal year ownership is resolved from the explicit fiscal-year IDs rather than from the active company context.
     */
    private static function _validateTransferFiscalYears(int $sourceFiscalYearId, int $targetFiscalYearId): array
    {
        $fiscalYears = FiscalYear::whereKey([$sourceFiscalYearId, $targetFiscalYearId])->get()->keyBy('id');

        $source = $fiscalYears->get($sourceFiscalYearId);
        $target = $fiscalYears->get($targetFiscalYearId);
        $errors = [];

        if (! $source || ! $target) {
            return [__('The fiscal year could not be resolved.')];
        }

        if ($source->isClosed() || $target->isClosed()) {
            $errors[] = __('This fiscal year is already closed.');
        }

        return $errors;
    }

    private static function _executeInvoiceChainTransfer(Invoice $invoice, int $targetFiscalYearId, User $user, bool $transferDependencies): array
    {
        $invValidation = self::_validateInvoiceDependencies($invoice, $targetFiscalYearId, $transferDependencies);
        $errors = $invValidation['errors'];

        $returnedCheck = self::_checkReturnedInvoiceDeps($invoice, $targetFiscalYearId, $transferDependencies);
        $errors = array_merge($errors, $returnedCheck['errors']);

        $ancillaryValidations = self::_validateInvoiceAncillaryCosts($invoice, $targetFiscalYearId, $transferDependencies);
        $original = $returnedCheck['source'] ?? null;
        $originalAncillaryValidations = $returnedCheck['needed'] && $original
            ? self::_validateInvoiceAncillaryCosts($original, $targetFiscalYearId, $transferDependencies)
            : [];
        foreach ([...$ancillaryValidations, ...$originalAncillaryValidations] as $validation) {
            $errors = array_merge($errors, $validation['errors']);
        }

        if ($errors) {
            return ['success' => false, 'errors' => array_values(array_unique($errors))];
        }

        $warnings = [];
        $postInTarget = $invoice->status->isApproved() || $invoice->isSentToMoadian();
        // Keep the existing atomic transfer for sent invoices that have never been posted locally.
        $strictPosting = $invoice->isSentToMoadian() && ! $invoice->status->isApproved();

        $targetOriginal = null;
        if ($returnedCheck['exists']) {
            $targetOriginal = $returnedCheck['target'];
        } elseif ($returnedCheck['needed']) {
            $targetOriginal = self::_transferInvoiceRecord(
                $original, $targetFiscalYearId, $user, $returnedCheck['validation'], $originalAncillaryValidations,
                $transferDependencies, $postInTarget || $original->status->isApproved() || $original->isSentToMoadian(),
                $strictPosting, $warnings,
            );
            $warnings[] = __('Source invoice #:number was created in the target fiscal year.', ['number' => $original->number]);
        }

        self::_transferInvoiceRecord(
            $invoice, $targetFiscalYearId, $user, $invValidation, $ancillaryValidations,
            $transferDependencies, $postInTarget, $strictPosting, $warnings, $targetOriginal,
        );

        return ['success' => true, 'warnings' => $warnings];
    }

    private static function _loadInvoiceTransferRelations(Invoice $invoice): void
    {
        self::_withActiveFiscalYear($invoice->fiscal_year_id, fn () => $invoice->load([
            'customer', 'items.itemable', 'moadianHistories', 'payments.payer', 'payments.settlementSubjectRelation',
            'payments.document.transactions.subject', 'ancillaryCosts.customer', 'ancillaryCosts.items.product',
        ]));
    }

    private static function _validateInvoiceAncillaryCosts(Invoice $invoice, int $targetFiscalYearId, bool $transferDependencies): array
    {
        return $invoice->ancillaryCosts->keyBy('id')->map(
            fn (AncillaryCost $cost) => self::_validateAncillaryCostItemsDependencies($cost, $targetFiscalYearId, $transferDependencies)
        )->all();
    }

    private static function _transferInvoiceRecord(
        Invoice $source,
        int $targetFiscalYearId,
        User $user,
        array $validation,
        array $ancillaryValidations,
        bool $transferDependencies,
        bool $postInTarget,
        bool $strictPosting,
        array &$warnings,
        ?Invoice $original = null,
    ): Invoice {
        if ($transferDependencies) {
            $validation = self::_withActiveFiscalYear($source->fiscal_year_id, fn () => self::_materializeInvoiceDependencies($validation, $targetFiscalYearId));
        }

        $warehouseId = $source->invoice_type->isVoid() ? $original?->warehouse_id : null;
        $ambiguousWarehouse = false;
        $warehouseId ??= self::_matchTargetWarehouse($source, $targetFiscalYearId, $transferDependencies, $ambiguousWarehouse);
        $target = self::_createInvoiceInTarget($source, $targetFiscalYearId, $user, $validation, $original?->id, $warehouseId, $postInTarget);

        if ($postInTarget) {
            try {
                if ($source->invoice_type->isVoid() && ! $original) {
                    throw ValidationException::withMessages(['invoice' => __('The original invoice must be approved in the target fiscal year.')]);
                }
                if ($source->items->contains('itemable_type', Product::class) && $warehouseId === null) {
                    throw ValidationException::withMessages([
                        'warehouse_id' => $ambiguousWarehouse
                            ? __('Warehouse for invoice :number could not be uniquely matched in the target fiscal year.', ['number' => $source->number])
                            : __('Warehouse for invoice :number does not exist in the target fiscal year. Enable Create missing dependencies or create it first.', ['number' => $source->number]),
                    ]);
                }
                self::_withPostingContext($targetFiscalYearId, fn () => self::_approveTransferredInvoice($target, $user));
            } catch (ValidationException $exception) {
                if ($strictPosting) {
                    throw $exception;
                }
                $warnings[] = __('Invoice #:number was transferred as unapproved. :reason', [
                    'number' => $source->number, 'reason' => self::_validationReason($exception),
                ]);
            }
        }

        foreach ($source->ancillaryCosts->sortBy([['date', 'asc'], ['id', 'asc']]) as $cost) {
            $costValidation = $ancillaryValidations[$cost->id];
            if ($transferDependencies) {
                $costValidation = self::_withActiveFiscalYear($source->fiscal_year_id, fn () => self::_materializeAncillaryCostDependencies($costValidation, $targetFiscalYearId));
            }
            $newCost = self::_createAncillaryCostInTarget($cost, $targetFiscalYearId, $target->id, $costValidation);
            if ($target->status->isApproved() && $cost->status->isApproved()) {
                try {
                    self::_withPostingContext($targetFiscalYearId, function () use ($newCost, $user) {
                        $decision = AncillaryCostService::getChangeStatusValidation($newCost);
                        if (! $decision['allowed']) {
                            throw ValidationException::withMessages(['ancillary_cost' => $decision['reason']]);
                        }

                        app(AncillaryCostService::class)->changeAncillaryCostStatus($newCost, 'approve', $user);
                    });
                } catch (ValidationException $exception) {
                    $warnings[] = __('Ancillary cost #:number was transferred as unapproved. :reason', [
                        'number' => $cost->number, 'reason' => self::_validationReason($exception),
                    ]);
                }
            }
        }

        self::_transferBankServiceFeeConfig($source, $targetFiscalYearId);
        self::_withPostingContext($targetFiscalYearId, function () use ($source, $target, $targetFiscalYearId, $user, $validation, &$warnings) {
            self::_transferInvoicePayments($source, $target, $targetFiscalYearId, $user, $validation['customer_id'], $warnings);
        });

        return $target;
    }

    private static function _validationReason(ValidationException $exception): string
    {
        return collect($exception->errors())->flatten()->unique()->implode(' ');
    }

    private static function _transferInvoicePayments(Invoice $sourceInvoice, Invoice $targetInvoice, int $targetFiscalYearId, User $user, ?int $targetCustomerId, array &$warnings): void
    {
        foreach ($sourceInvoice->payments->sortBy([['date', 'asc'], ['id', 'asc']]) as $payment) {
            $targetSettlementSubjectId = null;
            $sourceSettlementSubject = self::_withActiveFiscalYear($sourceInvoice->fiscal_year_id, fn () => $payment->settlementSubject());
            if ($sourceSettlementSubject) {
                $targetSettlementSubjectId = self::_findOrCreateSubjectInTarget($sourceSettlementSubject, $targetFiscalYearId)->id;
            }

            $newPayment = new Payment;
            $newPayment->fill(collect($payment->getAttributes())->except([
                'id', 'invoice_id', 'document_id', 'payer_id', 'settlement_subject_id', 'cheque_id', 'creator_id',
                'created_at', 'updated_at',
            ])->toArray());
            $newPayment->invoice_id = $targetInvoice->id;
            $newPayment->payer_id = $targetCustomerId;
            $newPayment->settlement_subject_id = $targetSettlementSubjectId;
            $newPayment->creator_id = $user->id;
            $newPayment->cheque_id = null;
            $newPayment->document_id = null;
            if ($payment->document_id) {
                $newPayment->status = PaymentStatus::UNAPPROVED;
            }
            $newPayment->save();

            if (! $payment->document) {
                continue;
            }

            try {
                if (! $targetInvoice->status->isApproved()) {
                    throw ValidationException::withMessages(['payment' => __('The invoice must be approved before recording a payment.')]);
                }

                if ($payment->cheque_id) {
                    // Deliberate: the cheque lifecycle owns this voucher. Transfer its posted entries without copying the cheque.
                    DB::transaction(function () use ($payment, $targetFiscalYearId, $user, $newPayment) {
                        $newDocument = self::_transferDocumentOnly($payment->document, $targetFiscalYearId, $user, $newPayment->id, Payment::class);
                        DocumentService::changeDocumentStatus($newDocument, $user, 'approved');
                        $newPayment->update(['document_id' => $newDocument->id, 'status' => PaymentStatus::APPROVED]);
                    });

                    continue;
                }

                $decision = app(PaymentService::class)->repostTransferredPayment($user, $newPayment);
                if ($decision->hasErrors()) {
                    throw ValidationException::withMessages(['payment' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
                }
            } catch (ValidationException $exception) {
                $warnings[] = __('Payment #:number was transferred without an accounting document. :reason', [
                    'number' => $payment->id, 'reason' => self::_validationReason($exception),
                ]);
            }
        }
    }

    private static function _transferBankServiceFeeConfig(Invoice $sourceInvoice, int $targetFiscalYearId): void
    {
        if (Config::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $targetFiscalYearId)
            ->where('key', 'bank_service_fee')
            ->whereNotNull('value')
            ->exists()) {
            return;
        }

        $sourceConfig = Config::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $sourceInvoice->fiscal_year_id)
            ->where('key', 'bank_service_fee')
            ->first();

        if (! $sourceConfig || ! $sourceConfig->value) {
            return;
        }

        $sourceSubject = Subject::withoutGlobalScopes()->find((int) $sourceConfig->value);
        if (! $sourceSubject) {
            return;
        }

        $targetSubject = self::_findOrCreateSubjectInTarget($sourceSubject, $targetFiscalYearId);
        Config::withoutGlobalScope(FiscalYearScope::class)->updateOrCreate(
            ['fiscal_year_id' => $targetFiscalYearId, 'key' => 'bank_service_fee'],
            collect($sourceConfig->getAttributes())->except(['id', 'fiscal_year_id'])->merge(['value' => (string) $targetSubject->id])->toArray(),
        );
    }

    private static function _withActiveFiscalYear(int $fiscalYearId, callable $callback): mixed
    {
        $previous = config('active-fiscal-year-id');
        config(['active-fiscal-year-id' => $fiscalYearId]);

        try {
            return $callback();
        } finally {
            config(['active-fiscal-year-id' => $previous]);
        }
    }

    private static function _createInvoiceInTarget(Invoice $invoice, int $targetFiscalYearId, User $user, array $validation, ?int $returnedInvoiceId, ?int $warehouseId, bool $postInTarget): Invoice
    {
        $sentToMoadian = $invoice->isSentToMoadian();
        $number = $sentToMoadian
            ? $invoice->number
            : self::_nextInvoiceNumber($targetFiscalYearId, $invoice->invoice_type, $returnedInvoiceId);

        $numberService = app(InvoiceNumberService::class);
        if ($sentToMoadian && $numberService->numberIsTaken($invoice->invoice_type, (float) $number, $targetFiscalYearId, $returnedInvoiceId)) {
            throw ValidationException::withMessages(['number' => __('Invoice number :number is already in use in the target fiscal year.', ['number' => $number])]);
        }

        $orderError = $numberService->orderViolation($invoice->invoice_type, (float) $number, $invoice->date->toDateString(), $targetFiscalYearId, returnedInvoiceId: $returnedInvoiceId);
        if ($orderError) {
            throw ValidationException::withMessages(['number' => $orderError]);
        }

        $newInvoice = new Invoice;
        $newInvoice->number = $number;
        $newInvoice->date = $invoice->date;
        $newInvoice->ship_date = $invoice->ship_date;
        $newInvoice->ship_via = $invoice->ship_via;
        $newInvoice->description = $invoice->description;
        $newInvoice->invoice_type = $invoice->invoice_type;
        $newInvoice->status = $postInTarget ? InvoiceStatus::UNAPPROVED : $invoice->status;
        $newInvoice->vat = $invoice->vat;
        $newInvoice->amount = $invoice->amount;
        $newInvoice->subtraction = $invoice->subtraction;
        $newInvoice->title = $invoice->title;
        $newInvoice->customer_id = $validation['customer_id'];
        $newInvoice->creator_id = $user->id;
        $newInvoice->fiscal_year_id = $targetFiscalYearId;
        $newInvoice->document_id = null;
        $newInvoice->returned_invoice_id = $returnedInvoiceId;

        $newInvoice->warehouse_id = $warehouseId;
        $newInvoice->transferred_from_invoice_id = $invoice->id;

        if ($sentToMoadian) {
            $newInvoice->taxID = $invoice->taxID;
        }

        self::_withActiveFiscalYear($targetFiscalYearId, fn () => $newInvoice->save());

        if ($sentToMoadian) {
            foreach ($invoice->moadianHistories->sortBy('id') as $history) {
                $copy = $history->replicate(['invoice_id']);
                $copy->created_at = $history->created_at;
                $copy->updated_at = $history->updated_at;
                $newInvoice->moadianHistories()->save($copy);
            }
        }

        foreach ($invoice->items as $item) {
            $targetItemableId = null;
            if ($item->itemable_type === Product::class) {
                $targetItemableId = $validation['product_mapping'][$item->itemable_id] ?? null;
            } elseif ($item->itemable_type === Service::class) {
                $targetItemableId = $validation['service_mapping'][$item->itemable_id] ?? null;
            }

            if ($targetItemableId === null) {
                if ($postInTarget) {
                    throw ValidationException::withMessages(['items' => __('An invoice item could not be matched in the target fiscal year.')]);
                }

                continue;
            }

            $newItem = new InvoiceItem;
            $newItem->invoice_id = $newInvoice->id;
            $newItem->itemable_type = $item->itemable_type;
            $newItem->itemable_id = $targetItemableId;
            $newItem->quantity = $item->quantity;
            $newItem->unit_price = $item->unit_price;
            $newItem->discount = $item->discount;
            $newItem->vat = $item->vat;
            $newItem->amount = $item->amount;
            $newItem->description = $item->description;
            $newItem->quantity_at = 0;
            $newItem->cog_after = 0;
            $newItem->save();

            if ($warehouseId && $item->itemable_type === Product::class) {
                self::_withActiveFiscalYear($targetFiscalYearId, function () use ($targetItemableId, $warehouseId) {
                    $product = Product::findOrFail($targetItemableId);
                    if (! $product->warehouseStocks()->exists()) {
                        app(ProductService::class)->assignWarehouse($product, $warehouseId);
                    }
                });
            }
        }

        return $newInvoice;
    }

    private static function _matchTargetWarehouse(Invoice $invoice, int $targetFiscalYearId, bool $transferDependencies, bool &$ambiguous = false): ?int
    {
        if (! $invoice->warehouse_id) {
            return null;
        }

        $source = Warehouse::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $invoice->fiscal_year_id)->find($invoice->warehouse_id);
        if (! $source) {
            return null;
        }

        $target = Warehouse::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId);
        foreach (['code', 'name'] as $attribute) {
            if (filled($source->{$attribute})) {
                $matches = (clone $target)->where($attribute, $source->{$attribute})->limit(2)->pluck('id');
                if ($matches->count() === 1) {
                    return (int) $matches->sole();
                }
                $ambiguous = $ambiguous || $matches->isNotEmpty();
            }
        }

        if ($transferDependencies && ! $ambiguous && $invoice->items->contains('itemable_type', Product::class)) {
            return Warehouse::create([
                'fiscal_year_id' => $targetFiscalYearId,
                ...$source->only(['name', 'code', 'description']),
            ])->id;
        }

        return null;
    }

    private static function _withPostingContext(int $fiscalYearId, callable $callback): mixed
    {
        return self::_withActiveFiscalYear($fiscalYearId, function () use ($callback) {
            $previousConfig = config('amir');
            $globals = Config::withoutGlobalScope(FiscalYearScope::class)->whereNull('fiscal_year_id')->get();
            config(['amir' => $globals->concat(Config::query()->get())->whereNotNull('value')->pluck('value', 'key')->all()]);

            try {
                return $callback();
            } finally {
                config(['amir' => $previousConfig]);
            }
        });
    }

    private static function _approveTransferredInvoice(Invoice $invoice, User $user): void
    {
        $decision = InvoiceService::getChangeStatusDecision($invoice, InvoiceStatus::APPROVED);
        if ($decision->hasErrors()) {
            throw ValidationException::withMessages(['invoice' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
        }

        app(InvoiceService::class)->changeInvoiceStatus($invoice, 'approved', $user);
    }

    private static function _createAncillaryCostInTarget(AncillaryCost $ac, int $targetFiscalYearId, int $targetInvoiceId, array $acValidation): AncillaryCost
    {
        $newAc = new AncillaryCost;
        $newAc->number = $ac->number;
        $newAc->type = $ac->type;
        $newAc->amount = $ac->amount;
        $newAc->vat = $ac->vat;
        $newAc->date = $ac->date;
        $newAc->status = InvoiceStatus::UNAPPROVED;
        $newAc->fiscal_year_id = $targetFiscalYearId;
        $newAc->invoice_id = $targetInvoiceId;
        $newAc->customer_id = $acValidation['customer_id'];
        $newAc->document_id = null;
        $newAc->save();

        foreach ($ac->items as $item) {
            $targetProductId = $acValidation['product_mapping'][$item->product_id] ?? null;
            if ($targetProductId === null) {
                continue;
            }

            $newItem = new AncillaryCostItem;
            $newItem->ancillary_cost_id = $newAc->id;
            $newItem->product_id = $targetProductId;
            $newItem->type = $item->type;
            $newItem->amount = $item->amount;
            $newItem->save();
        }

        return $newAc;
    }

    private static function _transferDocumentOnly(Document $document, int $targetFiscalYearId, User $user, ?int $documentableId = null, ?string $documentableType = null, bool $unapproved = false): Document
    {
        $subjectMapping = [];
        foreach ($document->transactions as $transaction) {
            if (! $transaction->subject) {
                continue;
            }
            $sid = $transaction->subject->id;
            if (! isset($subjectMapping[$sid])) {
                $subjectMapping[$sid] = self::_findOrCreateSubjectInTarget($transaction->subject, $targetFiscalYearId)->id;
            }
        }

        $newDoc = new Document;
        $newDoc->title = $document->title;
        $newDoc->number = self::_nextDocumentNumber($targetFiscalYearId);
        $newDoc->date = $document->date;
        $newDoc->creator_id = $user->id;
        $newDoc->approver_id = $unapproved ? null : $document->approver_id;
        $newDoc->approved_at = $unapproved ? null : $document->approved_at;
        $newDoc->fiscal_year_id = $targetFiscalYearId;
        $newDoc->documentable_id = $documentableId;
        $newDoc->documentable_type = $documentableType;
        $newDoc->save();

        foreach ($document->transactions as $transaction) {
            if (! $transaction->subject || ! isset($subjectMapping[$transaction->subject->id])) {
                continue;
            }

            $newTx = new Transaction;
            $newTx->document_id = $newDoc->id;
            $newTx->subject_id = $subjectMapping[$transaction->subject->id];
            $newTx->user_id = $transaction->user_id;
            $newTx->value = $transaction->value;
            $newTx->desc = $transaction->desc;
            $newTx->save();
        }

        return $newDoc;
    }

    private static function _nextDocumentNumber(int $targetFiscalYearId): int
    {
        $maxNumber = Document::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->max('number');

        return ((int) floor((float) ($maxNumber ?? 0))) + 1;
    }

    private static function _nextInvoiceNumber(int $targetFiscalYearId, mixed $invoiceType, ?int $returnedInvoiceId = null, ?string $date = null): int
    {
        return app(InvoiceNumberService::class)->nextNumber(InvoiceType::fromName($invoiceType), $targetFiscalYearId, $date, $returnedInvoiceId);
    }

    private static function _invoiceTypeValue(mixed $invoiceType): int
    {
        return InvoiceType::fromName($invoiceType)->value;
    }

    private static function _checkReturnedInvoiceDeps(Invoice $invoice, int $targetFiscalYearId, bool $transferDependencies): array
    {
        if (! $invoice->returned_invoice_id) {
            return ['needed' => false, 'errors' => [], 'exists' => false, 'target' => null, 'source' => null, 'validation' => null];
        }

        $source = Invoice::withoutGlobalScope(FiscalYearScope::class)->find($invoice->returned_invoice_id);

        if (! $source) {
            return ['needed' => false, 'errors' => [], 'exists' => false, 'target' => null, 'source' => null, 'validation' => null];
        }

        $targetInvoices = Invoice::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId);
        $existing = (clone $targetInvoices)->where('transferred_from_invoice_id', $source->id)->orderBy('id')->first();
        if (! $existing) {
            $legacy = $targetInvoices->whereNull('transferred_from_invoice_id')->where('number', $source->number)
                ->where('invoice_type', self::_invoiceTypeValue($source->invoice_type))->first();
            if ($legacy && $source->isSentToMoadian()) {
                $existing = $legacy;
            } elseif ($legacy && $legacy->date->equalTo($source->date)) {
                $sourceCustomerName = self::_withActiveFiscalYear($source->fiscal_year_id, fn () => $source->customer?->name);
                $targetCustomerName = self::_withActiveFiscalYear($targetFiscalYearId, fn () => $legacy->customer?->name);
                if ($sourceCustomerName === $targetCustomerName) {
                    $existing = $legacy;
                }
            }
        }

        if ($existing && $source->isSentToMoadian()) {
            $sourceReference = $source->moadianReferenceNumber();
            $sameSubmission = ($source->taxID && $source->taxID === $existing->taxID)
                || ($sourceReference && $sourceReference === $existing->moadianReferenceNumber());
            if (! $sameSubmission) {
                return ['needed' => false, 'errors' => [__('Invoice number :number is already in use in the target fiscal year.', ['number' => $source->number])]];
            }
        }

        if ($existing) {
            return ['needed' => false, 'errors' => [], 'exists' => true, 'target' => $existing, 'source' => $source, 'validation' => null];
        }

        $legacyTransferError = self::_legacyInvoiceTransferError($source, $targetFiscalYearId);
        if ($legacyTransferError !== null) {
            return ['needed' => false, 'errors' => [$legacyTransferError]];
        }

        self::_loadInvoiceTransferRelations($source);
        $validation = self::_validateInvoiceDependencies($source, $targetFiscalYearId, $transferDependencies);

        return [
            'needed' => true,
            'errors' => $validation['errors'],
            'exists' => false,
            'target' => null,
            'source' => $source,
            'validation' => $validation,
        ];
    }

    private static function _validateInvoiceDependencies(Invoice $invoice, int $targetFiscalYearId, bool $transferDependencies = false): array
    {
        $errors = [];
        $customerId = null;
        $productMapping = [];
        $serviceMapping = [];
        $missingCustomer = null;
        $customerNeedingSubject = null;
        $missingProducts = [];
        $missingServices = [];

        if ($invoice->customer) {
            $targetCustomer = Customer::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $invoice->customer->name)->first();

            if ($targetCustomer) {
                $customerId = $targetCustomer->id;
                if ($transferDependencies
                    && self::_customerAccountingSubject($invoice->customer)
                    && ! self::_customerAccountingSubject($targetCustomer)) {
                    $customerNeedingSubject = $invoice->customer;
                }
            } elseif ($transferDependencies) {
                $missingCustomer = $invoice->customer;
            } else {
                $errors[] = __('Customer ":name" does not exist in the target fiscal year.', ['name' => $invoice->customer->name]);
            }
        }

        foreach ($invoice->items as $item) {
            if ($item->itemable_type === Product::class && $item->itemable) {
                if (! isset($productMapping[$item->itemable_id])) {
                    $target = Product::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $item->itemable->name)->first();

                    if ($target) {
                        $productMapping[$item->itemable_id] = $target->id;
                    } elseif ($transferDependencies) {
                        $missingProducts[$item->itemable_id] = $item->itemable;
                    } else {
                        $errors[] = __('Product ":name" does not exist in the target fiscal year.', ['name' => $item->itemable->name]);
                    }
                }
            } elseif ($item->itemable_type === Service::class && $item->itemable) {
                if (! isset($serviceMapping[$item->itemable_id])) {
                    $target = Service::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $item->itemable->name)->first();

                    if ($target) {
                        $serviceMapping[$item->itemable_id] = $target->id;
                    } elseif ($transferDependencies) {
                        $missingServices[$item->itemable_id] = $item->itemable;
                    } else {
                        $errors[] = __('Service ":name" does not exist in the target fiscal year.', ['name' => $item->itemable->name]);
                    }
                }
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'customer_id' => $customerId,
            'customer_needing_subject' => $customerNeedingSubject,
            'product_mapping' => $productMapping,
            'service_mapping' => $serviceMapping,
            'missing_customer' => $missingCustomer,
            'missing_products' => $missingProducts,
            'missing_services' => $missingServices,
        ];
    }

    private static function _validateAncillaryCostItemsDependencies(AncillaryCost $ac, int $targetFiscalYearId, bool $transferDependencies = false): array
    {
        $errors = [];
        $customerId = null;
        $productMapping = [];
        $missingCustomer = null;
        $missingProducts = [];

        if ($ac->customer) {
            $targetCustomer = Customer::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $ac->customer->name)->first();

            if ($targetCustomer) {
                $customerId = $targetCustomer->id;
            } elseif ($transferDependencies) {
                $missingCustomer = $ac->customer;
            } else {
                $errors[] = __('Customer ":name" (ancillary cost) does not exist in the target fiscal year.', ['name' => $ac->customer->name]);
            }
        }

        foreach ($ac->items as $item) {
            if ($item->product && ! isset($productMapping[$item->product_id])) {
                $target = Product::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $item->product->name)->first();

                if ($target) {
                    $productMapping[$item->product_id] = $target->id;
                } elseif ($transferDependencies) {
                    $missingProducts[$item->product_id] = $item->product;
                } else {
                    $errors[] = __('Product ":name" does not exist in the target fiscal year.', ['name' => $item->product->name]);
                }
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'customer_id' => $customerId,
            'product_mapping' => $productMapping,
            'missing_customer' => $missingCustomer,
            'missing_products' => $missingProducts,
        ];
    }

    private static function _materializeInvoiceDependencies(array $validation, int $targetFiscalYearId): array
    {
        $customerToMaterialize = $validation['missing_customer'] ?? $validation['customer_needing_subject'];
        if ($customerToMaterialize) {
            $validation['customer_id'] = self::_findOrCreateCustomerInTarget($customerToMaterialize, $targetFiscalYearId)->id;
        }

        foreach ($validation['missing_products'] as $sourceId => $product) {
            $validation['product_mapping'][$sourceId] = self::_findOrCreateProductInTarget($product, $targetFiscalYearId)->id;
        }

        foreach ($validation['missing_services'] as $sourceId => $service) {
            $validation['service_mapping'][$sourceId] = self::_findOrCreateServiceInTarget($service, $targetFiscalYearId)->id;
        }

        return $validation;
    }

    private static function _materializeAncillaryCostDependencies(array $validation, int $targetFiscalYearId): array
    {
        if ($validation['customer_id'] === null && $validation['missing_customer']) {
            $validation['customer_id'] = self::_findOrCreateCustomerInTarget($validation['missing_customer'], $targetFiscalYearId)->id;
        }

        foreach ($validation['missing_products'] as $sourceId => $product) {
            $validation['product_mapping'][$sourceId] = self::_findOrCreateProductInTarget($product, $targetFiscalYearId)->id;
        }

        return $validation;
    }

    private static function _findOrCreateCustomerInTarget(Customer $source, int $targetFiscalYearId): Customer
    {
        $sourceSubject = self::_customerAccountingSubject($source);
        $existing = Customer::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $source->name)->first();

        if ($existing) {
            if (! self::_customerAccountingSubject($existing) && $sourceSubject) {
                self::_attachCustomerSubjectInTarget($existing, $sourceSubject);
            }

            return $existing;
        }

        $customer = new Customer;
        $customer->fill(collect($source->getAttributes())->except(['id', 'fiscal_year_id', 'group_id', 'introducer_id', 'subject_id', 'created_at', 'updated_at'])->toArray());
        $customer->fiscal_year_id = $targetFiscalYearId;
        $customerGroup = self::_findOrCreateGroupInTarget(
            $source->group_id,
            $source->fiscal_year_id,
            CustomerGroup::class,
            ['subject_id'],
            $targetFiscalYearId,
        );
        $customer->group_id = $customerGroup?->id;
        $customer->introducer_id = null;
        $customer->subject_id = null;

        self::_withActiveFiscalYear($targetFiscalYearId, fn () => $customer->saveQuietly());

        if ($sourceSubject) {
            self::_attachCustomerSubjectInTarget($customer, $sourceSubject);
        }

        return $customer;
    }

    private static function _attachCustomerSubjectInTarget(Customer $customer, Subject $sourceSubject): void
    {
        $subject = self::_findOrCreateSubjectInTarget($sourceSubject, $customer->fiscal_year_id, requireNewSubject: true);

        $subject->subjectable()->associate($customer);
        $subject->save();
        $customer->updateQuietly(['subject_id' => $subject->id]);
        $customer->setRelation('subject', $subject);
    }

    private static function _customerAccountingSubject(Customer $customer): ?Subject
    {
        $subject = Subject::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $customer->fiscal_year_id)
            ->where('subjectable_type', $customer->getMorphClass())
            ->where('subjectable_id', $customer->id)
            ->first();

        if ($subject || ! $customer->subject_id) {
            return $subject;
        }

        $legacySubject = Subject::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $customer->fiscal_year_id)
            ->find($customer->subject_id);

        if (! $legacySubject || $legacySubject->subjectable_type !== null || $legacySubject->subjectable_id !== null) {
            return null;
        }

        $linkedToAnotherCustomer = DB::table('customers')->where('subject_id', $legacySubject->id)->where('id', '<>', $customer->id)->exists();

        if ($linkedToAnotherCustomer || self::_subjectIsUsedByAnotherAccountingEntity($legacySubject)) {
            return null;
        }

        return $legacySubject;
    }

    private static function _subjectIsUsedByAnotherAccountingEntity(Subject $subject): bool
    {
        $subjectReferences = [
            'products' => ['income_subject_id', 'sales_returns_subject_id', 'cogs_subject_id', 'inventory_subject_id'],
            'product_groups' => ['income_subject_id', 'sales_returns_subject_id', 'cogs_subject_id', 'inventory_subject_id'],
            'services' => ['subject_id', 'cogs_subject_id', 'sales_returns_subject_id'],
            'service_groups' => ['subject_id', 'cogs_subject_id', 'sales_returns_subject_id'],
            'customer_groups' => ['subject_id'],
            'bank_accounts' => ['subject_id'],
            'payments' => ['settlement_subject_id'],
        ];

        foreach ($subjectReferences as $table => $columns) {
            $query = DB::table($table)->where($columns[0], $subject->id);
            foreach (array_slice($columns, 1) as $column) {
                $query->orWhere($column, $subject->id);
            }

            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    private static function _findOrCreateProductInTarget(Product $source, int $targetFiscalYearId): Product
    {
        $existing = Product::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $source->name)->first()
            ?? Product::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('code', $source->code)->first()
            ?? ($source->external_sku !== null && $source->external_sku !== ''
                ? Product::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('external_sku', $source->external_sku)->first()
                : null);

        if ($existing) {
            return $existing;
        }

        $source->loadMissing('incomeSubject', 'salesReturnsSubject', 'cogsSubject', 'inventorySubject');
        $subjectColumns = ['income_subject_id', 'sales_returns_subject_id', 'cogs_subject_id', 'inventory_subject_id'];
        $product = new Product;
        $product->fill(collect($source->getAttributes())->except(['id', 'fiscal_year_id', 'group', 'subject_id', ...$subjectColumns, 'created_at', 'updated_at'])->toArray());
        $product->fiscal_year_id = $targetFiscalYearId;
        $product->quantity = 0;
        $product->average_cost = 0;
        $productGroup = self::_findOrCreateGroupInTarget(
            $source->group,
            $source->fiscal_year_id,
            ProductGroup::class,
            ['sales_returns_subject_id', 'income_subject_id', 'cogs_subject_id', 'inventory_subject_id', 'buyId', 'sellId'],
            $targetFiscalYearId,
        );
        $product->group = $productGroup?->id;

        self::_withActiveFiscalYear($targetFiscalYearId, fn () => $product->save());

        $relations = [
            'income_subject_id' => 'incomeSubject',
            'sales_returns_subject_id' => 'salesReturnsSubject',
            'cogs_subject_id' => 'cogsSubject',
            'inventory_subject_id' => 'inventorySubject',
        ];
        $mapped = [];
        foreach ($relations as $column => $relation) {
            if (! $source->$relation) {
                continue;
            }

            $subject = self::_findOrCreateSubjectInTarget($source->$relation, $targetFiscalYearId);
            $subject->subjectable()->associate($product);
            $subject->save();
            $mapped[$column] = $subject->id;
        }
        if ($mapped) {
            $product->updateQuietly($mapped);
        }

        return $product;
    }

    private static function _findOrCreateServiceInTarget(Service $source, int $targetFiscalYearId): Service
    {
        $existing = Service::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('name', $source->name)->first()
            ?? Service::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('code', $source->code)->first();

        if ($existing) {
            return $existing;
        }

        $source->loadMissing('subject', 'cogsSubject', 'salesReturnsSubject');
        $subjectColumns = ['subject_id', 'cogs_subject_id', 'sales_returns_subject_id'];
        $service = new Service;
        $service->fill(collect($source->getAttributes())->except(['id', 'fiscal_year_id', 'group', ...$subjectColumns, 'created_at', 'updated_at'])->toArray());
        $service->fiscal_year_id = $targetFiscalYearId;
        $serviceGroup = self::_findOrCreateGroupInTarget(
            $source->group,
            $source->fiscal_year_id,
            ServiceGroup::class,
            ['subject_id', 'cogs_subject_id', 'sales_returns_subject_id'],
            $targetFiscalYearId,
        );
        $service->group = $serviceGroup?->id;

        self::_withActiveFiscalYear($targetFiscalYearId, fn () => $service->save());

        $relations = [
            'subject_id' => 'subject',
            'cogs_subject_id' => 'cogsSubject',
            'sales_returns_subject_id' => 'salesReturnsSubject',
        ];
        $mapped = [];
        foreach ($relations as $column => $relation) {
            if (! $source->$relation) {
                continue;
            }

            $subject = self::_findOrCreateSubjectInTarget($source->$relation, $targetFiscalYearId);
            $subject->subjectable()->associate($service);
            $subject->save();
            $mapped[$column] = $subject->id;
        }
        if ($mapped) {
            $service->updateQuietly($mapped);
        }

        return $service;
    }

    private static function _findOrCreateGroupInTarget(?int $sourceGroupId, int $sourceFiscalYearId, string $groupClass, array $subjectColumns, int $targetFiscalYearId): CustomerGroup|ProductGroup|ServiceGroup|null
    {
        if (! $sourceGroupId) {
            return null;
        }

        $sourceGroup = $groupClass::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $sourceFiscalYearId)
            ->find($sourceGroupId);

        if (! $sourceGroup) {
            return null;
        }

        $targetGroup = $groupClass::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $targetFiscalYearId)
            ->where('name', $sourceGroup->name)
            ->first();

        if ($targetGroup) {
            return $targetGroup;
        }

        $targetGroup = new $groupClass;
        $targetGroup->fill(collect($sourceGroup->getAttributes())->except(['id', 'fiscal_year_id', 'created_at', 'updated_at', ...$subjectColumns])->toArray());
        $targetGroup->fiscal_year_id = $targetFiscalYearId;

        $mappedSubjects = [];
        foreach ($subjectColumns as $column) {
            $sourceSubjectId = $sourceGroup->{$column};
            if (! $sourceSubjectId) {
                continue;
            }

            $sourceSubject = Subject::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceFiscalYearId)
                ->find($sourceSubjectId);

            if (! $sourceSubject) {
                continue;
            }

            $targetSubject = self::_findOrCreateSubjectInTarget($sourceSubject, $targetFiscalYearId);
            $targetGroup->{$column} = $targetSubject->id;
            $mappedSubjects[] = $targetSubject;
        }

        $targetGroup->save();

        foreach ($mappedSubjects as $subject) {
            $subject->subjectable()->associate($targetGroup);
            $subject->save();
        }

        return $targetGroup;
    }

    private static function _findOrCreateSubjectInTarget(Subject $sourceSubject, int $targetFiscalYearId, bool $requireNewSubject = false): Subject
    {
        $chain = self::_buildAncestorChain($sourceSubject);
        $lastInTarget = null;

        foreach ($chain as $ancestor) {
            $inTarget = Subject::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetFiscalYearId)->where('code', $ancestor->code)->first();

            // A subject can be used by another account even if its polymorphic owner is empty.
            if ($inTarget && $requireNewSubject && $ancestor->is($sourceSubject)) {
                throw ValidationException::withMessages([
                    'subject_code' => __('Subject code :code already exists in the target fiscal year. Assign the customer a suitable accounting subject before retrying.', ['code' => $inTarget->formattedCode()]),
                ]);
            }

            if (! $inTarget) {
                $inTarget = new Subject;
                $inTarget->code = $ancestor->code;
                $inTarget->name = $ancestor->name;
                $inTarget->type = $ancestor->type;
                $inTarget->is_permanent = $ancestor->is_permanent ?? null;
                $inTarget->fiscal_year_id = $targetFiscalYearId;
                $inTarget->parent_id = $lastInTarget?->id ?? null;
                $inTarget->save();
            }

            $lastInTarget = $inTarget;
        }

        return $lastInTarget;
    }

    private static function _buildAncestorChain(Subject $subject): array
    {
        $chain = [];
        $current = $subject;
        $visited = [];

        while ($current) {
            if (isset($visited[$current->id])) {
                break;
            }

            $visited[$current->id] = true;
            array_unshift($chain, $current);

            $current = $current->parent_id ? Subject::withoutGlobalScope(FiscalYearScope::class)->find($current->parent_id) : null;
        }

        return $chain;
    }
}
