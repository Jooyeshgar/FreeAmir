<?php

namespace App\Services;

use App\DTO\InvoiceStatusDecision;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Extensions\Events\VoidInvoiceCreated;
use App\Models\AncillaryCost;
use App\Models\Cheque;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    public static function canEditSentToMoadian(?Invoice $invoice, ?User $user = null): bool
    {
        return $invoice !== null && $user !== null && self::isEligibleForMoadianEdit($invoice) && $user->can('moadian.edit-sent-invoices');
    }

    public static function isEligibleForMoadianEdit(Invoice $invoice): bool
    {
        if (! in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_SELL, InvoiceType::VOID], true) || ! $invoice->isSentToMoadian()) {
            return false;
        }

        if ($invoice->invoice_type === InvoiceType::VOID) {
            return true;
        }

        $voidInvoice = $invoice->relationLoaded('voidInvoice') ? $invoice->getRelation('voidInvoice') : $invoice->voidInvoice()->first();

        return $voidInvoice === null || ! $voidInvoice->status->isApproved();
    }

    /**
     * Shared invoice search/filter used by both the REST API and the MCP read tools.
     * Filter keys: q (number/title/external reference/id search), number (exact),
     * external_reference_id (exact), invoice_type, status, customer_id,
     * date_from, date_to (Gregorian Y-m-d), with_customer, with_items.
     */
    public static function searchQuery(array $filters = []): Builder
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $invoiceType = $filters['invoice_type'] ?? null;
        $status = $filters['status'] ?? null;
        $customerId = isset($filters['customer_id']) && $filters['customer_id'] !== null && $filters['customer_id'] !== '' ? (int) $filters['customer_id'] : null;

        $query = Invoice::query();

        if (! empty($filters['with_customer'])) {
            $query->with('customer:id,name');
        }

        if (! empty($filters['with_items'])) {
            $query->with('items.itemable');
        }

        if (! empty($filters['exact_number'])) {
            $query->where('number', $filters['exact_number']);
        }

        $externalReferenceId = isset($filters['external_reference_id']) && $filters['external_reference_id'] !== null
            ? trim((string) $filters['external_reference_id'])
            : '';
        if ($externalReferenceId !== '') {
            $query->where('external_reference_id', $externalReferenceId);
        }

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($search, $escaped) {
                $q->where('number', 'like', "%{$escaped}%")
                    ->orWhere('title', 'like', "%{$escaped}%")
                    ->orWhere('external_reference_id', 'like', "%{$escaped}%");

                if (ctype_digit($search) && (int) $search > 0) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        if ($invoiceType !== null && $invoiceType !== '') {
            $query->where('invoice_type', $invoiceType instanceof InvoiceType ? $invoiceType->value : $invoiceType);
        }

        if ($status !== null && $status !== '' && $status !== []) {
            if (is_array($status)) {
                $query->whereIn('status', array_map(
                    fn ($value) => $value instanceof InvoiceStatus ? $value->value : $value,
                    $status
                ));
            } else {
                $query->where('status', $status instanceof InvoiceStatus ? $status->value : $status);
            }
        }

        if ($customerId !== null && $customerId > 0) {
            $query->where('customer_id', $customerId);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('date', '<=', $filters['date_to']);
        }

        return $query->orderByDesc('date')->orderByDesc('id');
    }

    public static function formatSummary(Invoice $invoice, string $currency, bool $includeCustomerName = true): array
    {
        $invoiceType = InvoiceType::tryFrom((int) ($invoice->invoice_type?->value ?? $invoice->invoice_type));
        $status = $invoice->status instanceof InvoiceStatus
            ? $invoice->status
            : InvoiceStatus::tryFrom((int) $invoice->status);

        $rawDate = $invoice->date?->format('Y-m-d');
        $jalaliDate = $rawDate !== null ? (gregorian_to_jalali_date($rawDate, '/', '-') ?: null) : null;
        $amount = self::decimalAmount($invoice->amount);
        [$whole, $fraction] = explode('.', $amount);
        $whole = preg_replace('/\B(?=(?:[0-9]{3})+\z)/', ',', $whole);
        $fraction = rtrim($fraction, '0');
        $formattedAmount = $fraction === '' ? $whole : $whole.'.'.$fraction;

        return [
            'id' => (int) $invoice->id,
            'number' => $invoice->number !== null ? (string) $invoice->number : null,
            'title' => $invoice->title,
            'type' => $invoiceType?->valueName(),
            'type_label' => $invoiceType?->label(),
            'status' => $status?->valueName(),
            'status_label' => $status?->label(),
            'customer_id' => $invoice->customer_id !== null ? (int) $invoice->customer_id : null,
            'customer_name' => $includeCustomerName ? ($invoice->customer?->name ?? null) : null,
            'date' => $rawDate,
            'jalali_date' => $jalaliDate,
            'amount' => $amount,
            'formatted_amount' => $formattedAmount.' '.$currency,
            'vat' => self::decimalAmount($invoice->vat),
            'subtraction' => self::decimalAmount($invoice->subtraction),
            'external_reference_id' => $invoice->external_reference_id,
        ];
    }

    public static function decimalAmount(string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HALF_UP);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function formatItems(Invoice $invoice): array
    {
        return $invoice->items->map(function ($item): array {
            $itemable = $item->itemable;

            return [
                'id' => (int) $item->id,
                'item_type' => $item->itemable_type ? strtolower(class_basename($item->itemable_type)) : null,
                'item_id' => $item->itemable_id !== null ? (int) $item->itemable_id : null,
                'item_code' => $itemable?->code ?? null,
                'item_name' => $itemable?->name ?? null,
                'item_external_sku' => $itemable?->external_sku ?? null,
                'quantity' => (float) ($item->quantity ?? 0),
                'unit_price' => self::decimalAmount($item->unit_price),
                'discount' => self::decimalAmount($item->discount),
                'vat' => self::decimalAmount($item->vat),
                'amount' => self::decimalAmount($item->amount),
                'description' => $item->description,
            ];
        })->values()->all();
    }

    /**
     * Create a document, its transactions, an invoice and invoice items.
     * The document and transactions are generated automatically from invoice data.
     *
     * @param  array  $invoiceData  - Invoice details including customer_id, date, invoice_type, etc.
     * @param  array  $items  - Invoice items with product_id, quantity, discount, etc.
     * @param  Closure(Invoice): void|null  $extensionPersister  runs inside the invoice's save transaction
     * @return array ['document' => Document, 'invoice' => Invoice]
     *
     * @throws ValidationException
     */
    public static function createInvoice(User $user, array $invoiceData, array $items = [], bool $approved = false, ?Closure $extensionPersister = null): array
    {
        $fiscalYearId = $invoiceData['fiscal_year_id'] ?? getActiveFiscalYear();
        $reference = trim((string) ($invoiceData['external_reference_id'] ?? ''));
        if (isset($invoiceData['external_reference_id'])) {
            $invoiceData['external_reference_id'] = $reference !== '' ? $reference : null;
        }

        return FiscalYearOperationLockService::transaction($fiscalYearId, function () use ($user, $invoiceData, $items, $approved, $extensionPersister, $fiscalYearId, $reference) {
            if ($reference !== '' && self::findActiveInvoiceByExternalReference($fiscalYearId, $reference, lockForUpdate: true) !== null) {
                throw ValidationException::withMessages([
                    'external_reference_id' => __('An invoice with this external reference ID already exists in the selected fiscal year.'),
                ]);
            }

            $result = self::persistInvoice($user, $invoiceData, $items, $approved, $extensionPersister);

            return self::withOversellWarning($result);
        }, inventoryPosting: $approved && $invoiceData['invoice_type'] !== InvoiceType::SELL, externalReference: $reference !== '', attempts: 5);
    }

    private static function persistInvoice(User $user, array $invoiceData, array $items, bool $approved, ?Closure $extensionPersister): array
    {
        self::ensureCommercialInvoiceWorkflow($invoiceData['invoice_type']);
        app(FiscalYearMutationGuard::class)->ensureOpen($invoiceData['fiscal_year_id'] ?? getActiveFiscalYear());

        $date = $invoiceData['date'] ?? now()->toDateString();
        $items = self::assignWarehouseToItems($items, $invoiceData['warehouse_id'] ?? null);

        if ($invoiceData['invoice_type'] === InvoiceType::BEGINNING_INVENTORY) {
            return self::createBeginningInventory($user, $invoiceData, $items, $date, $approved, $extensionPersister);
        }

        $transactionBuilder = new InvoiceTransactionBuilder($items, $invoiceData);
        $buildResult = $transactionBuilder->build();

        $createdDocument = null;
        $createdInvoice = self::createInvoiceWithoutApproval($user, $invoiceData, $items, $buildResult, $date, $extensionPersister);

        if ($approved) {

            if ($createdInvoice->invoice_type === InvoiceType::SELL) {
                $createdInvoice->update(['status' => InvoiceStatus::READY_TO_APPROVE]);

                return [
                    'document' => null,
                    'invoice' => $createdInvoice,
                ];
            }

            if (! self::getChangeStatusValidation($createdInvoice)->canProceed) {
                return [
                    'document' => null,
                    'invoice' => $createdInvoice,
                ];
            }

            $transactions = $buildResult['transactions'];

            $documentData = [
                'date' => $date,
                'title' => $invoiceData['title'] ?? (__('Invoice #').($invoiceData['number'] ?? '')),
                'number' => $invoiceData['document_number'] ?? null,
            ];

            try {
                DB::transaction(function () use ($documentData, $user, $transactions, $invoiceData, $items, &$createdDocument, &$createdInvoice) {
                    self::assertInventoryOrder($createdInvoice, InvoiceStatus::APPROVED);
                    self::assertOriginalSaleIsActive($createdInvoice);
                    $createdDocument = DocumentService::createDocument($user, $documentData, $transactions);
                    DocumentService::changeDocumentStatus($createdDocument, $user, 'approved');

                    $invoiceData['document_id'] = $createdDocument->id;
                    $invoiceData['status'] = InvoiceStatus::APPROVED;

                    $createdInvoice->update($invoiceData);

                    DocumentService::syncDocumentable($createdDocument, $createdInvoice);

                    ProductService::addProductsQuantities($items, $createdInvoice->invoice_type);
                    self::syncInvoiceItems($createdInvoice, $items);

                    $createdInvoice->refresh();
                    CostOfGoodsService::updateProductsAverageCost($createdInvoice);

                    self::syncCOGAfterForInvoiceItems($createdInvoice);
                });
            } catch (ValidationException $exception) {
                $inactiveOriginalSaleError = __('invoices.status_change.original_sale_must_be_approved');
                $invoiceErrors = $exception->errors()['invoice'] ?? [];

                if ($createdInvoice->invoice_type === InvoiceType::RETURN_SELL && in_array($inactiveOriginalSaleError, $invoiceErrors, true)) {
                    return [
                        'document' => null,
                        'invoice' => $createdInvoice->refresh(),
                    ];
                }

                throw $exception;
            }
        }

        return [
            'document' => $createdDocument,
            'invoice' => $createdInvoice,
        ];
    }

    private static function createBeginningInventory(User $user, array $invoiceData, array $items, string $date, bool $approved, ?Closure $extensionPersister = null): array
    {
        self::assertBeginningInventoryWarehouseAvailable($invoiceData['warehouse_id']);

        $invoice = Invoice::create([
            ...$invoiceData,
            'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
            'customer_id' => null,
            'document_id' => null,
            'status' => InvoiceStatus::PENDING,
            'creator_id' => $user->id,
            'date' => $date,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => collect($items)->sum(fn (array $item) => (float) ($item['quantity'] ?? 0) * (float) ($item['unit'] ?? 0)),
        ]);

        self::syncInvoiceItems($invoice, $items, false);

        if ($extensionPersister !== null) {
            $extensionPersister($invoice);
        }

        if ($approved) {
            $invoice->unsetRelation('items');
            $invoice->load('items');
            (new self)->approveInvoice($invoice, $user);
        }

        $invoice->refresh();

        return ['document' => $invoice->document, 'invoice' => $invoice];
    }

    private static function createInvoiceWithoutApproval(User $user, array $invoiceData, array $items, array $buildResult, string $date, ?Closure $extensionPersister = null)
    {
        $invoiceData['document_id'] = null;
        $invoiceData['vat'] = $buildResult['totalVat'];
        $invoiceData['amount'] = $buildResult['totalAmount'];
        $invoiceData['creator_id'] = $user->id;
        $invoiceData['date'] = $date;
        $invoiceData['title'] = $invoiceData['title'] ?? (__('Invoice #').($invoiceData['number'] ?? ''));
        $invoiceData['status'] = $invoiceData['invoice_type'] === InvoiceType::SELL ? InvoiceStatus::PRE_INVOICE : InvoiceStatus::PENDING;

        $createdInvoice = Invoice::create($invoiceData);

        self::syncInvoiceItems($createdInvoice, $items);

        if ($extensionPersister !== null) {
            $extensionPersister($createdInvoice);
        }

        return $createdInvoice;
    }

    /**
     * Update an existing invoice and its related document/transactions.
     *
     *
     *
     * @param  Closure(Invoice): void|null  $extensionPersister  runs inside the invoice's update transaction
     * @return array ['document' => Document, 'invoice' => Invoice]
     *
     * @throws ValidationException
     */
    public static function updateInvoice(int $invoiceId, array $invoiceData, array $items = [], bool $approved = false, ?Closure $extensionPersister = null, bool $allowSentToMoadian = false, ?string $editVersion = null, bool $allowApprovedFinancialEdit = true): array
    {
        $original = Invoice::withoutGlobalScopes()->findOrFail($invoiceId);
        app(FiscalYearMutationGuard::class)->ensureOpen($original);
        $editVersion ??= self::editVersion($original);

        return FiscalYearOperationLockService::transaction((int) $original->fiscal_year_id, function () use ($original, $invoiceData, $items, $approved, $extensionPersister, $allowSentToMoadian, $editVersion, $allowApprovedFinancialEdit) {
            $invoice = Invoice::lockForUpdate()->findOrFail($original->id);
            if (! hash_equals($editVersion, self::editVersion($invoice))) {
                throw ValidationException::withMessages(['invoice' => __('The invoice has changed. Reload it before editing.')]);
            }

            if (array_key_exists('external_reference_id', $invoiceData)) {
                $reference = trim((string) $invoiceData['external_reference_id']);
                if (($reference !== '' ? $reference : null) !== $invoice->external_reference_id) {
                    throw ValidationException::withMessages([
                        'external_reference_id' => __('The external reference ID cannot be changed.'),
                    ]);
                }
                unset($invoiceData['external_reference_id']);
            }

            $result = self::persistInvoiceUpdate($invoice->id, $invoiceData, $items, $approved || $invoice->status->isApproved(), $extensionPersister, $allowSentToMoadian, $allowApprovedFinancialEdit);

            return self::withOversellWarning($result);
        }, inventoryPosting: ($approved && $original->invoice_type !== InvoiceType::SELL) || $original->status->isApproved(), attempts: 5);
    }

    private static function withOversellWarning(array $result): array
    {
        $invoice = $result['invoice'];
        if ($invoice->status->isApproved()
            && in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true)
            && WarehouseProductStock::query()
                ->where('warehouse_id', $invoice->warehouse_id)
                ->whereIn('product_id', self::getProductIdsFromInvoice($invoice))
                ->where('quantity', '<', 0)
                ->exists()) {
            $result['warning'] = __('product_oversell_allowed');
        }

        return $result;
    }

    public static function editVersion(Invoice $invoice): string
    {
        // Hash the same data displayed by the edit form when its relations are already loaded.
        $invoice->loadMissing('document', 'items');

        return hash('sha256', json_encode([
            $invoice->getRawOriginal(),
            $invoice->document?->getRawOriginal('number'),
            $invoice->items->sortBy('id')->values()->map(fn (InvoiceItem $item) => $item->getRawOriginal())->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private static function persistInvoiceUpdate(int $invoiceId, array $invoiceData, array $items, bool $approved, ?Closure $extensionPersister, bool $allowSentToMoadian, bool $allowApprovedFinancialEdit): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen(Invoice::withoutGlobalScopes()->findOrFail($invoiceId));

        $invoice = Invoice::findOrFail($invoiceId);
        self::ensureCommercialInvoiceWorkflow($invoice->invoice_type);
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);
        $canEditSentToMoadian = $allowSentToMoadian && self::canEditSentToMoadian($invoice, auth()->user());
        if ($invoice->isSentToMoadian() && ! $canEditSentToMoadian) {
            throw ValidationException::withMessages(['invoice' => __('Editing is not allowed for invoices sent to Moadian.')]);
        }

        $requestedInvoiceType = InvoiceType::tryFromName($invoiceData['invoice_type'] ?? null);

        if ($requestedInvoiceType !== $invoice->invoice_type) {
            throw ValidationException::withMessages([
                'invoice_type' => __('The invoice type cannot be changed.'),
            ]);
        }

        if ($invoice->invoice_type->isBeginningInventory()) {
            return self::updateBeginningInventory($invoice, $invoiceData, $items, $approved, $extensionPersister, $allowApprovedFinancialEdit);
        }

        $wasApproved = $invoice->status->isApproved();
        $invoiceData = self::normalizeInvoiceData($invoiceData);
        $items = self::assignWarehouseToItems($items, $invoiceData['warehouse_id'] ?? null);

        $transactionBuilder = new InvoiceTransactionBuilder($items, $invoiceData);
        $buildResult = $transactionBuilder->build();

        if ($wasApproved) {
            $invoice->load('items');
            $replacement = clone $invoice;
            $replacement->fill($invoiceData);
            $documentNumber = $invoiceData['document_number'] ?? null;
            $documentNumberChanged = $documentNumber !== null
                && InvoiceNumberService::decimalNumber($documentNumber) !== InvoiceNumberService::decimalNumber($invoice->document?->number ?? 0);
            $financialChange = $replacement->date->ne($invoice->date)
                || (float) $replacement->number !== (float) $invoice->number
                || (int) $replacement->customer_id !== (int) $invoice->customer_id
                || (int) $replacement->warehouse_id !== (int) $invoice->warehouse_id
                || (int) $replacement->returned_invoice_id !== (int) $invoice->returned_invoice_id
                || (float) $replacement->subtraction !== (float) $invoice->subtraction
                || self::financialItems(self::itemsFormatterForSyncingInvoiceItems($invoice)) !== self::financialItems($items);

            if (($financialChange || $documentNumberChanged) && ! $allowApprovedFinancialEdit) {
                throw ValidationException::withMessages(['invoice' => __('Financial edits to approved invoices require approval permission.')]);
            }

            if ($documentNumberChanged) {
                if (Document::where('number', $documentNumber)->whereKeyNot($invoice->document_id)->exists()) {
                    throw ValidationException::withMessages(['document_number' => trans('validation.unique', ['attribute' => __('Document Number')])]);
                }
                if ($invoice->document === null) {
                    throw ValidationException::withMessages(['document_number' => __('The invoice has changed. Reload it before editing.')]);
                }
            }

            if (! $financialChange) {
                if ($documentNumberChanged) {
                    $invoice->document->update(['number' => $documentNumber]);
                }

                return self::updateInvoiceMetadata($invoice, $invoiceData, $items, $extensionPersister);
            }

            if ($invoice->ancillaryCosts()->where('status', InvoiceStatus::APPROVED)->exists()) {
                throw ValidationException::withMessages(['invoice' => __('Invoice has associated approved ancillary costs and cannot be edited.')]);
            }

            $productIds = array_unique(array_merge(self::getProductIdsFromInvoice($invoice), collect($items)
                ->where('itemable_type', 'product')->pluck('itemable_id')->all()));
            $replacement->setRelation('items', collect($items)->map(fn ($item) => new InvoiceItem([
                'itemable_type' => $item['itemable_type'] === 'product' ? Product::class : Service::class,
                'itemable_id' => $item['itemable_id'],
            ])));
            self::assertInventoryOrder($replacement, InvoiceStatus::APPROVED);

            if (self::hasLaterWarehouseTransfer($invoice, $productIds)
                || self::hasLaterWarehouseTransfer($replacement, $productIds)) {
                throw ValidationException::withMessages(['invoice' => __('The invoice has subsequent warehouse transfers.')]);
            }

            if (self::findConflictingInvoices($invoice, $productIds, InvoiceStatus::APPROVED)->isNotEmpty()
                || self::findConflictingInvoices($replacement, $productIds, InvoiceStatus::APPROVED)->isNotEmpty()) {
                throw ValidationException::withMessages(['invoice' => __('invoices.status_change.blocked_by_subsequent', ['invoices' => ''])]);
            }
        }

        $createdDocument = null;
        $handledApprovedEdit = false;

        // Keep the stock adjustment and replacement posting in one transaction.
        if ($approved && $wasApproved) {
            $handledApprovedEdit = true;
            if ($canEditSentToMoadian) {
                $previousSaleId = $invoice->returned_invoice_id;
                $lockedSales = collect();
                if ($invoice->invoice_type === InvoiceType::RETURN_SELL) {
                    // Match the lock order used when posting a return.
                    $lockedSales = Invoice::whereKey(array_filter([$previousSaleId, $invoiceData['returned_invoice_id']]))
                        ->where('invoice_type', InvoiceType::SELL)
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                }

                $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
                app(FiscalYearMutationGuard::class)->ensureOpen($invoice);
                if (! $invoice->status->isApproved() || ! self::canEditSentToMoadian($invoice, auth()->user())) {
                    throw ValidationException::withMessages(['invoice' => __('Editing is not allowed for invoices sent to Moadian.')]);
                }
                if ($invoice->invoice_type === InvoiceType::SELL) {
                    self::validatePostedReturnsForSaleEdit($invoice, $invoiceData, $items);
                } else {
                    $saleId = $invoiceData['returned_invoice_id'];
                    $sale = $lockedSales->get($saleId);
                    if ($invoice->returned_invoice_id !== $previousSaleId || ($saleId !== null && $sale === null)) {
                        throw ValidationException::withMessages(['returned_invoice_id' => __('The returned invoice ID is invalid.')]);
                    }
                    if ($sale !== null) {
                        self::validateLinkedReturnEdit($sale, $invoice, $invoiceData, $items);
                    }
                }
            }

            self::validateInvoiceCustomerChange($invoice, $invoiceData['customer_id']);

            $originalStatus = $invoice->status;
            $invoice->load('items');
            $originalReturn = $canEditSentToMoadian && $invoice->invoice_type === InvoiceType::RETURN_SELL ? clone $invoice : null;
            $replacement = clone $invoice;
            $replacement->fill($invoiceData);
            $replacement->setRelation('items', collect($items)->map(fn ($item) => new InvoiceItem([
                'itemable_type' => $item['itemable_type'] === 'product' ? Product::class : Service::class,
                'itemable_id' => $item['itemable_id'],
            ])));
            self::assertInventoryOrder($replacement, InvoiceStatus::APPROVED);

            if ($originalReturn === null) {
                ProductService::subProductsQuantities($invoice->items->toArray(), $invoice->invoice_type);
                $invoice->status = InvoiceStatus::UNAPPROVED;
                CostOfGoodsService::updateProductsAverageCost($invoice);
            }

            $existingDocument = $canEditSentToMoadian ? $invoice->document : null;
            if ($existingDocument !== null && $documentNumberChanged) {
                $existingDocument->update(['number' => $documentNumber]);
            }
            if ($invoice->document_id && $existingDocument === null) {
                DocumentService::deleteDocument($invoice->document_id);
                $invoice->document_id = null;
            }

            $invoiceData['vat'] = $buildResult['totalVat'];
            $invoiceData['amount'] = $buildResult['totalAmount'];
            $invoiceData['title'] = $invoiceData['title'] ?? (__('Invoice #').($invoiceData['number'] ?? ''));
            $invoiceData['status'] = InvoiceStatus::UNAPPROVED;
            $invoice->update($invoiceData);
            self::syncAncillaryCostsDate($invoice);
            self::syncInvoiceItems($invoice, $items, originalReturn: $originalReturn);

            if ($originalReturn !== null) {
                $invoice->load('items');
                ProductService::replaceSalesReturnStock($originalReturn, $invoice);
            }

            $createdDocument = self::createDocumentFromInvoiceItems(auth()->user(), $invoice, existingDocument: $existingDocument, documentNumber: $invoiceData['document_number'] ?? null);
            $invoice->update([
                ...$invoiceData,
                'status' => $originalStatus,
                'document_id' => $createdDocument->id,
            ]);

            if ($originalReturn === null) {
                ProductService::addProductsQuantities($items, $invoice->invoice_type);
            }
            self::syncInvoiceItems($invoice, $items, originalReturn: $originalReturn);
            $invoice->refresh();
            if ($originalReturn === null || self::returnCostInputsChanged($originalReturn, $invoice)) {
                CostOfGoodsService::updateProductsAverageCost($invoice);
            }
            self::syncCOGAfterForInvoiceItems($invoice);

            if ($extensionPersister !== null) {
                $extensionPersister($invoice);
            }

        } else {
            $invoice = self::updateInvoiceWithoutApproval($invoice, $invoiceData, $items, $buildResult, approved: $approved, extensionPersister: $extensionPersister);
        }

        if ($approved && ! $handledApprovedEdit) {

            if ($invoice->invoice_type === InvoiceType::SELL) {
                $invoice->update(['status' => InvoiceStatus::READY_TO_APPROVE]);

                return [
                    'document' => null,
                    'invoice' => $invoice,
                ];
            }

            if (! self::getChangeStatusValidation($invoice)->canProceed) {
                return [
                    'document' => null,
                    'invoice' => $invoice,
                ];
            }

            DB::transaction(function () use ($invoice, $invoiceData, $items, &$createdDocument) {
                self::assertInventoryOrder($invoice, InvoiceStatus::APPROVED);
                $createdDocument = self::createDocumentFromInvoiceItems(auth()->user(), $invoice);

                $invoiceData['status'] = InvoiceStatus::APPROVED;
                $invoiceData['document_id'] = $createdDocument->id;
                unset($invoiceData['document_number']); // Don't update invoice with document_number

                $invoice->update($invoiceData);

                // Add new quantities
                ProductService::addProductsQuantities($items, $invoice->invoice_type);

                self::syncInvoiceItems($invoice, $items);

                $invoice->refresh();

                CostOfGoodsService::updateProductsAverageCost($invoice);
                self::syncCOGAfterForInvoiceItems($invoice);
            });
        }

        return [
            'document' => $createdDocument,
            'invoice' => $invoice,
        ];
    }

    private static function financialItems(array $items): array
    {
        return collect($items)->map(fn (array $item) => [
            'type' => $item['itemable_type'],
            'id' => (int) $item['itemable_id'],
            'quantity' => round((float) $item['quantity'], 2),
            'unit' => round((float) $item['unit'], 2),
            'discount' => round((float) ($item['discount'] ?? 0), 2),
            'vat' => round((float) (($item['vat_is_value'] ?? false)
                ? ($item['vat'] ?? 0)
                : (($item['vat'] ?? 0) / 100) * ($item['quantity'] * $item['unit'] - ($item['discount'] ?? 0))), 2),
        ])->sortBy(['type', 'id'])->values()->all();
    }

    private static function updateInvoiceMetadata(Invoice $invoice, array $data, array $items, ?Closure $extensionPersister): array
    {
        $invoice->update(['title' => $data['title'] ?? $invoice->title, 'description' => $data['description'] ?? null]);
        $invoice->document?->update(['title' => $invoice->title]);
        foreach ($items as $item) {
            $invoice->items()->where('itemable_id', $item['itemable_id'])
                ->where('itemable_type', $item['itemable_type'] === 'product' ? Product::class : Service::class)
                ->update(['description' => $item['description'] ?? null]);
        }
        if ($extensionPersister !== null) {
            $extensionPersister($invoice);
        }

        return ['document' => $invoice->document, 'invoice' => $invoice->refresh()];
    }

    private static function validatePostedReturnsForSaleEdit(Invoice $sale, array $invoiceData, array $items): void
    {
        $returns = self::postedSalesReturns($sale);
        foreach ($returns as $return) {
            self::assertReturnDate($sale, $invoiceData['date'], $return->date->toDateString());
        }

        self::assertReturnedQuantities($items, $returns->flatMap->items);
    }

    private static function validateLinkedReturnEdit(Invoice $sale, Invoice $return, array $invoiceData, array $items): void
    {
        self::assertReturnDate($sale, $sale->date->toDateString(), $invoiceData['date']);
        self::assertReturnedQuantities($sale->items, self::postedSalesReturns($sale, $return->id)->flatMap->items->concat($items));
    }

    private static function postedSalesReturns(Invoice $sale, ?int $except = null): Collection
    {
        return Invoice::where('returned_invoice_id', $sale->id)
            ->where('invoice_type', InvoiceType::RETURN_SELL)
            ->when($except, fn ($query) => $query->whereKeyNot($except))
            ->where(fn ($query) => $query
                ->whereIn('status', [InvoiceStatus::APPROVED, InvoiceStatus::APPROVED_INACTIVE])
                ->orWhereNotNull('document_id'))
            ->with('items')
            ->lockForUpdate()
            ->get();
    }

    private static function assertReturnDate(Invoice $sale, string $saleDate, string $returnDate): void
    {
        if ($returnDate < $saleDate) {
            throw ValidationException::withMessages([
                'date' => __('Original invoice (:invoice) date is after return invoice date. Return invoice cannot be before its original invoice.', ['invoice' => $sale->number]),
            ]);
        }
    }

    private static function assertReturnedQuantities(iterable $saleItems, iterable $returnItems): void
    {
        $itemKey = fn (array|InvoiceItem $item) => (
            in_array($item['itemable_type'], [Product::class, 'product'], true) ? 'product' : 'service'
        ).':'.$item['itemable_id'];
        $saleQuantities = collect($saleItems)->groupBy($itemKey)->map(fn (Collection $lines) => round($lines->sum('quantity'), 2));
        $returnedItems = collect($returnItems)->groupBy($itemKey);

        foreach ($returnedItems as $key => $lines) {
            $sold = $saleQuantities->get($key, 0);
            if (round($lines->sum('quantity'), 2) > $sold) {
                throw ValidationException::withMessages([
                    'transactions' => __('The addition quantity for this item and its last returned invoice items cannot exceed the original invoice quantity of :quantity.', ['quantity' => $sold]),
                ]);
            }
        }
    }

    private static function returnCostInputsChanged(Invoice $original, Invoice $replacement): bool
    {
        $lines = fn (Invoice $invoice) => $invoice->items->where('itemable_type', Product::class)->keyBy('itemable_id')
            ->map(fn (InvoiceItem $item) => $item->only('quantity', 'amount', 'vat'))->sortKeys()->all();

        return $original->date->ne($replacement->date) || $lines($original) !== $lines($replacement);
    }

    private static function updateInvoiceWithoutApproval(Invoice $invoice, array $invoiceData, array $items, array $buildResult, bool $approved = false, ?Closure $extensionPersister = null)
    {
        self::validateInvoiceCustomerChange($invoice, $invoiceData['customer_id']);

        if ($invoice->status->isApproved()) {
            $replacement = clone $invoice;
            $replacement->fill($invoiceData);
            $replacement->setRelation('items', collect($items)->map(fn ($item) => new InvoiceItem([
                'itemable_type' => $item['itemable_type'] === 'product' ? Product::class : Service::class,
                'itemable_id' => $item['itemable_id'],
            ])));
            self::assertInventoryOrder($replacement, InvoiceStatus::APPROVED);
        }
        $invoiceData['vat'] = $buildResult['totalVat'];
        $invoiceData['amount'] = $buildResult['totalAmount'];
        $invoiceData['title'] = $invoiceData['title'] ?? (__('Invoice #').($invoiceData['number'] ?? ''));

        $invoice->update($invoiceData);
        self::syncAncillaryCostsDate($invoice);

        self::syncInvoiceItems($invoice, $items);

        if ($extensionPersister !== null) {
            $extensionPersister($invoice);
        }

        return $invoice;
    }

    private static function validateInvoiceCustomerChange(Invoice $invoice, int|string|null $customerId): void
    {
        if ((int) $customerId !== (int) $invoice->customer_id && $invoice->payments()->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => __('The customer cannot be changed while the invoice has payments.'),
            ]);
        }
    }

    private static function syncAncillaryCostsDate(Invoice $invoice): void
    {
        if (! $invoice->wasChanged('date')) {
            return;
        }

        $invoice->ancillaryCosts()->update(['date' => $invoice->date->toDateString()]);
    }

    private static function updateBeginningInventory(Invoice $invoice, array $invoiceData, array $items, bool $approved, ?Closure $extensionPersister = null, bool $allowApprovedFinancialEdit = true): array
    {
        $items = self::assignWarehouseToItems($items, $invoiceData['warehouse_id'] ?? null);

        if ($invoice->status->isApproved()) {
            $replacement = clone $invoice;
            $replacement->fill($invoiceData);
            if ($replacement->date->eq($invoice->date)
                && (float) $replacement->number === (float) $invoice->number
                && (int) $replacement->warehouse_id === (int) $invoice->warehouse_id
                && self::financialItems(self::itemsFormatterForSyncingInvoiceItems($invoice)) === self::financialItems($items)) {
                return self::updateInvoiceMetadata($invoice, $invoiceData, $items, $extensionPersister);
            }
            if (! $allowApprovedFinancialEdit) {
                throw ValidationException::withMessages(['invoice' => __('Financial edits to approved invoices require approval permission.')]);
            }
        }

        self::assertBeginningInventoryWarehouseAvailable($invoiceData['warehouse_id'], $invoice->id);

        $wasApproved = $invoice->status->isApproved();
        if ($wasApproved) {
            self::assertInventoryOrder($invoice, InvoiceStatus::UNAPPROVED);
            ProductService::subProductsQuantities($invoice->items->toArray(), $invoice->invoice_type);
            $invoice->status = InvoiceStatus::UNAPPROVED;
            CostOfGoodsService::updateProductsAverageCost($invoice);

            if ($invoice->document_id) {
                DocumentService::deleteDocument($invoice->document_id);
                $invoice->document_id = null;
            }
        }

        $invoice->update([
            'title' => $invoiceData['title'] ?? null,
            'date' => $invoiceData['date'],
            'number' => $invoiceData['number'],
            'warehouse_id' => $invoiceData['warehouse_id'],
            'description' => $invoiceData['description'] ?? null,
            'customer_id' => null,
            'document_id' => null,
            'status' => $wasApproved ? InvoiceStatus::UNAPPROVED : $invoice->status,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => collect($items)->sum(fn (array $item) => (float) ($item['quantity'] ?? 0) * (float) ($item['unit'] ?? 0)),
        ]);

        self::syncInvoiceItems($invoice, $items, false);

        if ($extensionPersister !== null) {
            $extensionPersister($invoice);
        }

        if ($approved) {
            $invoice->unsetRelation('items');
            $invoice->load('items');
            (new self)->approveInvoice($invoice, auth()->user() ?? User::findOrFail($invoice->creator_id));
        }

        $invoice->refresh();

        return ['document' => $invoice->document, 'invoice' => $invoice];
    }

    private static function assertBeginningInventoryWarehouseAvailable(int $warehouseId, ?int $exceptInvoiceId = null): void
    {
        $exists = Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
            ->where('warehouse_id', $warehouseId)
            ->when($exceptInvoiceId, fn ($query) => $query->whereKeyNot($exceptInvoiceId))
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('A beginning inventory already exists for the selected warehouse.'),
            ]);
        }
    }

    public static function syncCOGAfterForInvoiceItems(Invoice $invoice)
    {
        if (! in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::BEGINNING_INVENTORY], true)) {
            return;
        }

        $invoice->load('items.itemable');
        $invoiceItems = $invoice->items;

        if ($invoiceItems->isEmpty()) {
            return;
        }

        foreach ($invoiceItems as $item) {
            if (! $item->itemable) {
                continue;
            }
            if ($item->itemable_type !== Product::class) {
                continue;
            }

            $item->cog_after = $item->itemable->average_cost ?? 0;
            $item->update();
        }
    }

    /**
     * Delete invoice and its related document and transactions.
     */
    public static function deleteInvoice(int $invoiceId, bool $confirmed = true): bool
    {
        $invoice = Invoice::withoutGlobalScopes()->findOrFail($invoiceId);
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        return FiscalYearOperationLockService::transaction((int) $invoice->fiscal_year_id, function () use ($invoiceId, $confirmed, $invoice) {
            $invoice = Invoice::withoutGlobalScopes()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($invoice);
            self::ensureCommercialInvoiceWorkflow($invoice->invoice_type);
            if ($invoice->isSentToMoadian()) {
                throw ValidationException::withMessages(['invoice' => __('Deleting is not allowed for invoices sent to Moadian.')]);
            }

            if (! $confirmed && ($invoice->status->isApproved() || $invoice->payments()->exists())) {
                return false;
            }

            $chequeIds = $invoice->payments()->whereNotNull('cheque_id')->pluck('cheque_id')->unique();
            Cheque::whereIn('id', $chequeIds)->each(fn (Cheque $cheque) => app(ChequeService::class)->delete($cheque));

            if ($invoice->status->isApproved()) {
                self::assertInventoryOrder($invoice, InvoiceStatus::UNAPPROVED);
                $decision = self::evaluateStatusChange($invoice, InvoiceStatus::UNAPPROVED);
                if ($decision->hasErrors()) {
                    throw ValidationException::withMessages(['invoice' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
                }
                (new self)->unapproveInvoice($invoice);
            }

            foreach ($invoice->payments()->whereNull('cheque_id')->get() as $payment) {
                app(PaymentService::class)->deletePayment($payment);
            }

            app(ActivityLogService::class)->deleteModels($invoice->items()->getQuery());

            $invoice->delete();

            return true;
        });
    }

    private static function ensureCommercialInvoiceWorkflow(InvoiceType $type): void
    {
        if ($type === InvoiceType::INVENTORY_ADJUSTMENT) {
            throw ValidationException::withMessages(['invoice_type' => __('Use the inventory adjustment invoice screen.')]);
        }
    }

    private static function normalizeInvoiceData(array $invoiceData): array
    {
        $invoiceData = [
            'title' => $invoiceData['title'],
            'date' => $invoiceData['date'],
            'invoice_type' => $invoiceData['invoice_type'],
            'number' => isset($invoiceData['number']) ? InvoiceNumberService::decimalNumber($invoiceData['number']) : null,
            'customer_id' => $invoiceData['customer_id'] ?? null,
            'warehouse_id' => $invoiceData['warehouse_id'],
            'returned_invoice_id' => $invoiceData['returned_invoice_id'] ?? null,
            'document_number' => $invoiceData['document_number'] ?? null,
            'description' => $invoiceData['description'] ?? null,
            'subtraction' => floatval($invoiceData['subtraction'] ?? 0),
            'permanent' => isset($invoiceData['permanent']) ? (int) $invoiceData['permanent'] : 0,
            'invoice_id' => $invoiceData['invoice_id'] ?? null,
        ];

        return $invoiceData;
    }

    private static function assignWarehouseToItems(array $items, ?int $warehouseId): array
    {
        return array_map(fn (array $item) => [...$item, 'warehouse_id' => $warehouseId], $items);
    }

    /**
     * Persist invoice items for the given invoice, creating or updating each row via updateOrCreate.
     *
     * Called **after** ProductService::addProductsQuantities / subProductsQuantities has already
     * adjusted the product's stock level, so `$product->quantity` reflects the post-invoice state.
     * To recover the pre-invoice stock level (quantity_at) we reverse the effect:
     *
     *   - BUY / RETURN_SELL / BEGINNING_INVENTORY (stock was increased by this invoice):
     *       quantity_at = product.quantity − item.quantity
     *
     *   - SELL / RETURN_BUY (stock was decreased by this invoice):
     *       quantity_at = product.quantity + item.quantity
     *
     * After syncing, items that are no longer present in the new list are deleted,
     * and CostOfGoodsService::refreshProductCOGAfterItemsDeletion is invoked so that
     * COG snapshots on surviving items remain consistent.
     *
     * @param  Invoice  $invoice  The invoice whose items should be synced.
     * @param  array  $items  Raw item data from the form / service layer.
     *                        Each element must contain at minimum:
     *                        - itemable_type ('product' | 'service')
     *                        - itemable_id
     *                        - quantity
     *                        - unit  (unit price)
     *                        - discount  (optional, defaults to 0)
     *                        - vat            (optional, defaults to 0)
     *                        - vat_is_value   (optional bool – if true, vat is an absolute amount)
     *                        - description    (optional)
     */
    private static function syncInvoiceItems(Invoice $invoice, array $items, bool $refreshCostAfterDeletion = true, ?Invoice $originalReturn = null): void
    {
        $itemId = [];
        $originalProducts = $originalReturn?->items->where('itemable_type', Product::class)->keyBy('itemable_id');

        foreach ($items as $item) {

            $type = $item['itemable_type'] ?? null;

            if ($type == null) {
                continue;
            }

            $product = $type === 'product' ? Product::findOrFail($item['itemable_id']) : null;
            $service = $type === 'service' ? Service::findOrFail($item['itemable_id']) : null;

            $quantity = $item['quantity'] ?? 1;
            $unitPrice = $item['unit'];
            $itemDiscount = $item['discount'] ?? 0;

            $vatIsValue = $item['vat_is_value'] ?? false;
            $itemVat = $vatIsValue ? floatval($item['vat'] ?? 0) : (($item['vat'] ?? 0) / 100) * ($quantity * $unitPrice - $itemDiscount);

            // Calculate item amount (price - discount, VAT is separate but included in total)
            $itemAmount = $quantity * $unitPrice - $itemDiscount + $itemVat;

            $itemableType = $type === 'product' ? Product::class : Service::class;
            $itemableId = $item['itemable_id'];

            $quantityAt = 0;
            $cogAfter = $product?->average_cost ?? $unitPrice;
            if ($product) {
                $invoiceType = $invoice->invoice_type;
                if (in_array($invoiceType, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true)) {
                    $quantityAt = max(0, $product->quantity - $quantity);
                } elseif (in_array($invoiceType, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true)) {
                    $quantityAt = $product->quantity + $quantity;
                }

                $originalItem = $originalProducts?->get($product->id);
                if ($originalItem && $originalReturn->warehouse_id === $invoice->warehouse_id && $originalReturn->date->eq($invoice->date)) {
                    $quantityAt = $originalItem->quantity_at;
                }
                if ($originalItem && $originalReturn->returned_invoice_id === $invoice->returned_invoice_id) {
                    $cogAfter = $originalItem->cog_after;
                }
            }

            $invoiceItemData = [
                'invoice_id' => $invoice->id,
                'quantity' => $quantity,
                'cog_after' => $cogAfter,
                'quantity_at' => $quantityAt,
                'unit_price' => $unitPrice,
                'discount' => $itemDiscount,
                'vat' => $itemVat,
                'description' => $item['description'] ?? null,
                'amount' => $itemAmount,
                'itemable_type' => $itemableType,
                'itemable_id' => $itemableId,
            ];

            if (in_array($invoice->invoice_type, [InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY, InvoiceType::VOID]) && $invoice->returned_invoice_id) {
                $originalItem = InvoiceItem::where('invoice_id', $invoice->returned_invoice_id)
                    ->where('itemable_type', $itemableType)->where('itemable_id', $itemableId)->first();

                if ($originalItem) {
                    $invoiceItemData['cog_after'] = $originalItem->cog_after;
                }
            }

            $invoiceItem = InvoiceItem::updateOrCreate([
                'invoice_id' => $invoice->id,
                'itemable_id' => $itemableId,
                'itemable_type' => $itemableType,
            ], $invoiceItemData);

            $itemId[] = $invoiceItem->id;
        }

        if ($refreshCostAfterDeletion && $invoice->status->isApproved()) {
            CostOfGoodsService::refreshProductCOGAfterItemsDeletion($invoice, $itemId);
        }

        app(ActivityLogService::class)->deleteModels($invoice->items()->whereNotIn('id', $itemId)->getQuery());

        // Current balances include future transfers. Replay outgoing invoice lines
        // inside the posting transaction, including reapproval and approved edits.
        if (in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true) && $invoice->status->isApproved()) {
            $futureReceipts = WarehouseTransfer::query()
                ->where('is_active', true)
                ->where('to_warehouse_id', $invoice->warehouse_id)
                ->where('transferred_at', '>=', $invoice->date->copy()->addDay()->toDateString())
                ->select('product_id');

            $invoice->items()->where('itemable_type', Product::class)
                ->whereIn('itemable_id', $futureReceipts)
                ->with('itemable')->get()
                ->each(fn (InvoiceItem $item) => ProductService::recalculateQuantity($item->itemable, validateOnly: true, postingInvoice: $invoice));
        }
    }

    /**
     * Find an active (non-rejected, non-void, and not effectively voided) invoice
     * using the given external_reference_id within a fiscal year.
     */
    public static function findActiveInvoiceByExternalReference(
        int $fiscalYearId,
        string $externalReferenceId,
        ?int $exceptInvoiceId = null,
        bool $lockForUpdate = false,
    ): ?Invoice {
        $externalReferenceId = trim($externalReferenceId);
        if ($externalReferenceId === '') {
            return null;
        }

        $query = Invoice::withoutGlobalScopes()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('external_reference_id', $externalReferenceId)
            ->where('invoice_type', '!=', InvoiceType::VOID->value)
            ->where('status', '!=', InvoiceStatus::REJECTED->value)
            ->whereDoesntHave('voidInvoice', static function ($voidQuery): void {
                $voidQuery->withoutGlobalScopes()
                    ->where('status', InvoiceStatus::APPROVED);
            });

        if ($exceptInvoiceId !== null) {
            $query->whereKeyNot($exceptInvoiceId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function changeInvoiceStatus(Invoice $invoice, string $status, ?User $user = null, ?string $documentNumber = null, ?bool $confirmed = null): ?InvoiceStatusDecision
    {
        return $this->applyInvoiceStatusChange($invoice, $status, $user, null, $documentNumber, $confirmed);
    }

    public function approveCreatedInvoice(Invoice $invoice, ?string $documentNumber, bool $confirmed, bool $hadDraftErrors): ?InvoiceStatusDecision
    {
        return $this->applyInvoiceStatusChange($invoice, 'approved', null, null, $documentNumber, $confirmed, $hadDraftErrors);
    }

    /** @param list<int> $reversedConflictInvoiceIds Invoices already reversed in the current group transaction. */
    public function unapproveConflictDependent(Invoice $invoice, array $reversedConflictInvoiceIds): void
    {
        $this->applyInvoiceStatusChange($invoice, 'unapproved', null, $reversedConflictInvoiceIds);
    }

    private function applyInvoiceStatusChange(Invoice $invoice, string $status, ?User $user, ?array $reversedConflictInvoiceIds = null, ?string $documentNumber = null, ?bool $confirmed = null, bool $hadDraftErrors = false): ?InvoiceStatusDecision
    {
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            $confirmation = app(InventoryAdjustmentService::class)->changeStatus($invoice, InvoiceStatus::fromName($status), $user, $confirmed);
            $invoice->refresh();

            return $confirmation;
        }

        // Fail fast for closed years before opening a transaction or waiting on the invoice row lock.
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        $enforcesExternalReferenceUniqueness = in_array($status, ['ready_to_approve', 'approved', 'unapproved'], true);

        $confirmation = FiscalYearOperationLockService::transaction((int) $invoice->fiscal_year_id, function () use ($invoice, $status, $enforcesExternalReferenceUniqueness, $user, $reversedConflictInvoiceIds, $documentNumber, $confirmed, $hadDraftErrors) {
            if ($status === 'approved') {
                // Conflict resolution locks an original invoice before its linked returns.
                self::lockOriginalInvoiceBeforeReturn($invoice);
            }

            $invoice = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            // Recheck against the freshly loaded invoice after locking; the caller's model may be stale.
            app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

            // A repeated or concurrent approval must not post another accounting document for an invoice that is already approved.
            if ($status === 'approved' && $invoice->status->isApproved() && $invoice->document_id !== null) {
                return;
            }

            // Creation reports draft validation errors in the 201 response. New posting failures still throw 422.
            if ($hadDraftErrors) {
                $decision = self::evaluateStatusChange($invoice, $status);
                if ($decision->hasErrors()) {
                    return $decision;
                }
            }

            if (in_array($status, ['ready_to_approve', 'rejected'], true)
                && ($invoice->invoice_type !== InvoiceType::SELL
                    || $invoice->document_id !== null
                    || ! in_array($invoice->status, [InvoiceStatus::PRE_INVOICE, InvoiceStatus::READY_TO_APPROVE, InvoiceStatus::REJECTED], true))) {
                throw ValidationException::withMessages(['invoice' => __('Invalid status action.')]);
            }

            if (
                $enforcesExternalReferenceUniqueness
                && $invoice->invoice_type !== InvoiceType::VOID
                && $invoice->external_reference_id !== null
            ) {
                $conflicting = self::findActiveInvoiceByExternalReference(
                    (int) $invoice->fiscal_year_id,
                    $invoice->external_reference_id,
                    exceptInvoiceId: (int) $invoice->id,
                    lockForUpdate: true,
                );

                if ($conflicting !== null) {
                    throw ValidationException::withMessages([
                        'external_reference_id' => __('An invoice with this external reference ID already exists in the selected fiscal year.'),
                    ]);
                }
            }

            if ($status === 'unapproved' && $invoice->status->isUnapproved()) {
                return;
            }

            if (in_array($status, ['approved', 'approved_inactive', 'unapproved'], true)) {
                self::assertInventoryOrder($invoice, $status === 'approved' ? InvoiceStatus::APPROVED : InvoiceStatus::UNAPPROVED);
            }

            if (in_array($status, ['approved', 'approved_inactive', 'unapproved'], true) || $invoice->isSentToMoadian()) {
                $decision = self::evaluateStatusChange($invoice, $status, $reversedConflictInvoiceIds);
                $errors = $decision->messages->where('type', 'error')->pluck('text')
                    ->reject(fn ($message) => $status === 'approved' && $message === __('insufficient_quantity_for_product'));
                if ($errors->isNotEmpty()) {
                    throw ValidationException::withMessages(['invoice' => $errors->values()->all()]);
                }
                if ($confirmed === false && $decision->needsConfirmation && ! $decision->hasErrors()) {
                    return $decision;
                }
            }

            match ($status) {
                'ready_to_approve' => $invoice->update(['status' => InvoiceStatus::READY_TO_APPROVE]),
                'rejected' => $invoice->update(['status' => InvoiceStatus::REJECTED]),
                'approved' => $this->approveInvoice($invoice, $user ?? auth()->user(), null, $documentNumber),
                'approved_inactive' => $this->deactivateInvoice($invoice),
                'unapproved' => $invoice->status->isApproved()
                    ? $this->unapproveInvoice($invoice)
                    : $invoice->update(['status' => InvoiceStatus::UNAPPROVED]),
                default => null,
            };

            if ($status === 'approved') {
                $this->restoreInvoiceRelations($invoice, $user ?? auth()->user());
            }
        }, inventoryPosting: in_array($status, ['approved', 'approved_inactive', 'unapproved'], true), externalReference: true, attempts: 5);

        $invoice->refresh();

        return $confirmation;
    }

    /**
     * Approve the given invoice: create document, update quantities and COG.
     */
    private function approveInvoice(Invoice $invoice, User $user, ?Invoice $legacySale = null, ?string $documentNumber = null): void
    {
        // Conflict resolution locks the sale before acquiring the fiscal-year lock.
        $voidedDocument = $invoice->invoice_type->isVoid() ? self::lockVoidedSaleDocument($invoice) : null;
        self::assertInventoryOrder($invoice, InvoiceStatus::APPROVED);

        if ($invoice->invoice_type === InvoiceType::BEGINNING_INVENTORY) {
            // Rebuild the stored stock baseline from posted invoice history before
            // applying this opening. This removes unsupported quantities while
            // retaining legitimate earlier openings in other warehouses.
            $invoice->loadMissing('items.itemable');
            $invoice->items
                ->where('itemable_type', Product::class)
                ->pluck('itemable')
                ->filter()
                ->unique('id')
                ->each(fn (Product $product) => ProductService::recalculateQuantity($product));
        }

        $invoice->status = InvoiceStatus::APPROVED;
        $createdDocument = self::createDocumentFromInvoiceItems($user, $invoice, $voidedDocument, null, $documentNumber);
        $invoice->document_id = $createdDocument->id;
        $invoice->update();
        ProductService::addProductsQuantities($invoice->items->toArray(), $invoice->invoice_type, adjustWarehouse: $legacySale === null);
        self::syncInvoiceItems($invoice, self::itemsFormatterForSyncingInvoiceItems($invoice));
        $invoice->load('items.itemable');
        CostOfGoodsService::updateProductsAverageCost($invoice);
        if ($legacySale !== null) {
            // Reconcile the sale and cancellation together, including when the selected warehouse is empty.
            ProductService::assignWarehouseToLegacySale($legacySale, $invoice);
        }
        self::syncCOGAfterForInvoiceItems($invoice);
        self::shiftLaterSellSnapshots($invoice, true);
    }

    /**
     * Unapprove the given invoice: delete document, revert quantities and COG, and unapprove ancillary costs.
     */
    private function unapproveInvoice(Invoice $invoice): void
    {
        self::assertInventoryOrder($invoice, InvoiceStatus::UNAPPROVED);
        $invoice->status = InvoiceStatus::UNAPPROVED;
        $reversedDocumentId = $invoice->document_id;

        if ($invoice->document) {
            DocumentService::deleteDocument($invoice->document_id);
            $invoice->document_id = null;
        }
        $invoice->update();
        if (! $invoice->invoice_type->isBeginningInventory()) {
            self::unapproveAncillaryCostsOfInvoice($invoice);
            $invoice->unsetRelation('ancillaryCosts');
        }
        ProductService::subProductsQuantities($invoice->items->toArray(), $invoice->invoice_type);
        CostOfGoodsService::updateProductsAverageCost($invoice, $reversedDocumentId);
        self::shiftLaterSellSnapshots($invoice, false);
    }

    private function deactivateInvoice(Invoice $invoice): void
    {
        // Only costs reversed by this action retain their approval history.
        $approvedCosts = $invoice->ancillaryCosts()->where('status', InvoiceStatus::APPROVED)->get();
        $this->unapproveInvoice($invoice);
        foreach ($approvedCosts as $cost) {
            $cost->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        }
        $invoice->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
    }

    /** Restore the costs and payments reversed by single or bulk deactivation. */
    private function restoreInvoiceRelations(Invoice $invoice, User $user): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        // Restore this invoice's costs in date order before its payments.
        $ancillaryCostService = app(AncillaryCostService::class);
        foreach ($invoice->ancillaryCosts()->where('status', InvoiceStatus::APPROVED_INACTIVE)->orderBy('date')->orderBy('id')->get() as $ancillaryCost) {
            $validation = $ancillaryCostService->getChangeStatusValidation($ancillaryCost);
            if (! $validation['allowed']) {
                $reason = $validation['reason'] ?? __('unknown reason');
                throw ValidationException::withMessages([
                    'ancillary_cost' => [__('Invoice #:invoice_number: Ancillary Cost #:id cannot be approved due to: :reason', ['invoice_number' => $invoice->number, 'id' => $ancillaryCost->id, 'reason' => $reason])],
                ]);
            }
            $ancillaryCostService->changeAncillaryCostStatus($ancillaryCost, 'approve');
        }

        $paymentService = app(PaymentService::class);
        foreach ($invoice->payments()->where('status', PaymentStatus::UNAPPROVED)
            ->whereNotNull('invoice_unapproved_at')->whereNull('cheque_id')->orderBy('id')->get() as $payment) {
            $decision = $paymentService->approvePayment($user, $payment);
            if ($decision->hasErrors()) {
                throw ValidationException::withMessages([
                    'payment' => $decision->messages->map(fn ($message) => __('Invoice #:invoice_number: Payment #:id cannot be restored due to: :reason', [
                        'invoice_number' => $invoice->number,
                        'id' => $payment->id,
                        'reason' => $message->text,
                    ]))->all(),
                ]);
            }
        }
    }

    private function unapproveAncillaryCostsOfInvoice(Invoice $invoice): void
    {
        if (! $invoice->ancillaryCosts()->exists()) {
            return;
        }

        $AncillaryCostService = new AncillaryCostService;
        foreach ($invoice->ancillaryCosts as $ancillaryCost) {
            if (! $ancillaryCost->status->isApproved()) {
                continue;
            }
            $AncillaryCostService->changeAncillaryCostStatus($ancillaryCost, 'unapprove');
        }
    }

    private static function lockVoidedSaleDocument(Invoice $invoice): Document
    {
        $sale = $invoice->voidedInvoice()->where('invoice_type', InvoiceType::SELL)->lockForUpdate()->first();
        $document = $sale?->status->isApproved() ? $sale->document()->lockForUpdate()->first() : null;
        if ($document === null) {
            throw ValidationException::withMessages(['invoice' => __('Voided invoice is not approved')]);
        }

        return $document;
    }

    private static function createDocumentFromInvoiceItems(User $user, Invoice $invoice, ?Document $voidedDocument = null, ?Document $existingDocument = null, ?string $documentNumber = null)
    {
        self::assertOriginalSaleIsActive($invoice);

        $invoiceData = [
            'date' => $invoice->date,
            'invoice_type' => $invoice->invoice_type,
            'customer_id' => $invoice->customer_id,
            'number' => $invoice->number,
            'subtraction' => $invoice->subtraction ?? 0,
            'invoice_id' => $invoice->id ?? null,
            'returned_invoice_id' => $invoice->returned_invoice_id ?? null,
            'description' => $invoice->description ?? null,
            'title' => $invoice->title,
        ];

        if ($invoice->invoice_type->isVoid()) {
            $voidedDocument ??= self::lockVoidedSaleDocument($invoice);
            $buildResult['transactions'] = $voidedDocument->transactions()->lockForUpdate()->get()->map(fn ($transaction) => [
                'subject_id' => $transaction->subject_id,
                'desc' => __('For Void').' '.($transaction->desc ?? ''),
                'value' => -1 * $transaction->value,
            ])->all();
            $documentTitle = self::voidDocumentTitle($invoice);
        } else {
            $transactionBuilder = new InvoiceTransactionBuilder(self::itemsFormatterForSyncingInvoiceItems($invoice), $invoiceData);
            $buildResult = $transactionBuilder->build();
            $documentTitle = $invoiceData['title'] ?? (__('Invoice #').($invoiceData['number'] ?? ''));
        }

        $documentData = [
            'date' => $invoiceData['date'] ?? now()->toDateString(),
            'title' => $documentTitle,
            'number' => $documentNumber,
            'approved_at' => now(),
            'approver_id' => $user->id,
        ];

        if ($existingDocument !== null) {
            $document = $existingDocument;
            DocumentService::rebuildInvoicePosting($user, $document, $documentData, $buildResult['transactions']);
        } else {
            $document = DocumentService::createDocument($user, $documentData, $buildResult['transactions']);
            DocumentService::changeDocumentStatus($document, $user, 'approved');
        }
        DocumentService::syncDocumentable($document, $invoice);

        return $document;
    }

    private static function itemsFormatterForSyncingInvoiceItems(Invoice $invoice): array
    {
        return $invoice->items
            ->map(fn ($t, $i) => [
                'transaction_index' => $i,
                'itemable_id' => $t->itemable_id,
                'itemable_type' => $t->itemable_type === Product::class ? 'product' : 'service',
                'quantity' => $t->quantity,
                'description' => $t->description,
                'discount' => $t->discount,
                'vat' => $t->vat,
                'vat_is_value' => true,
                'unit' => $t->unit_price,
                'total' => $t->amount,
                'warehouse_id' => $invoice->warehouse_id,
            ])
            ->values()
            ->all();
    }

    public static function getChangeStatusValidation(Invoice $invoice): InvoiceStatusDecision
    {
        $productIds = self::getProductIdsFromInvoice($invoice);

        $nextStatus = $invoice->status->isApproved()
            ? InvoiceStatus::UNAPPROVED
            : InvoiceStatus::APPROVED;

        return self::decideInvoiceStatusChange($invoice, $productIds, $nextStatus);

    }

    private static function getProductIdsFromInvoice(Invoice $invoice): array
    {
        $productIds = $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')->toArray();

        return $productIds;
    }

    private static function assertInventoryOrder(Invoice $invoice, InvoiceStatus $nextStatus): void
    {
        // Serialize opening changes and ordinary posting in the same fiscal year.
        FiscalYearOperationLockService::lockInventoryPostingScope((int) $invoice->fiscal_year_id);
        $decision = new InvoiceStatusDecision;
        self::checkBeginningInventoryOrder($invoice, $nextStatus, $decision);

        if ($decision->hasErrors()) {
            throw ValidationException::withMessages([
                'beginning_inventory' => $decision->messages->pluck('text')->all(),
            ]);
        }

        if (self::hasLaterWarehouseTransfer($invoice, self::getProductIdsFromInvoice($invoice)) && ! self::isOpeningReactivation($invoice, $nextStatus)) {
            throw ValidationException::withMessages(['invoice' => __('The invoice has subsequent warehouse transfers.')]);
        }

        $adjustments = self::findConflictingInvoices($invoice, self::getProductIdsFromInvoice($invoice), $nextStatus, [InvoiceType::INVENTORY_ADJUSTMENT]);
        if ($adjustments->isNotEmpty()) {
            throw ValidationException::withMessages([
                'invoice' => __('invoices.status_change.blocked_by_subsequent', ['invoices' => $adjustments->pluck('number')->implode(', ')]),
            ]);
        }
    }

    private static function checkBeginningInventoryOrder(Invoice $invoice, InvoiceStatus $nextStatus, InvoiceStatusDecision $decision, array $reviewedTransferIds = []): void
    {
        if ($invoice->invoice_type->isBeginningInventory()) {
            // Product average cost is shared across warehouses. Even unrelated
            // products' movements must be inactive for this conservative rule.
            $posted = Invoice::normalInventoryMovements()
                ->where('status', InvoiceStatus::APPROVED)->get();

            if ($posted->isNotEmpty()) {
                $decision->addMessage('error', __('invoices.status_change.opening_requires_inactive_movements'));
                $posted->each(fn ($conflict) => $decision->addConflict($conflict));
            }

            if ($nextStatus->isApproved()) {
                // Strictly earlier dates also protect reactivation of purchases
                // created before the opening, including on the same day.
                $earlierMovements = Invoice::normalInventoryMovements()
                    ->whereIn('status', [InvoiceStatus::APPROVED, InvoiceStatus::APPROVED_INACTIVE])
                    ->whereDate('date', '<=', $invoice->date->toDateString())->get();

                if ($earlierMovements->isNotEmpty()) {
                    $decision->addMessage('error', __('invoices.status_change.opening_date_must_precede_movements'));
                    $earlierMovements->each(fn ($conflict) => $decision->addConflict($conflict));
                }
            }

            // Group reversal has already checked these transfers against the whole locked batch.
            // Only funded transfers remain active among them.
            if (! $nextStatus->isApproved() && app(TransferConflictService::class)
                ->dependentTransfers($invoice, seen: [WarehouseTransfer::class => $reviewedTransferIds])->isNotEmpty()) {
                $decision->addMessage('error', __('Dependent warehouse transfers must be deactivated before changing the beginning inventory.'));
            }

            // Other warehouses' openings still have to be undone in reverse
            // date/ID order when they contribute to the same product average.
            $laterOpenings = self::findConflictingInvoices($invoice, self::getProductIdsFromInvoice($invoice), $nextStatus, [InvoiceType::BEGINNING_INVENTORY]);
            if ($laterOpenings->isNotEmpty()) {
                $decision->addMessage('error', __('invoices.status_change.blocked_by_subsequent'));
                $laterOpenings->each(fn ($conflict) => $decision->addConflict($conflict));
            }

            return;
        }

        if (! $nextStatus->isApproved() || $invoice->items->where('itemable_type', Product::class)->isEmpty()) {
            return;
        }

        $openings = Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
            ->where('status', InvoiceStatus::APPROVED)
            ->whereDate('date', '>=', $invoice->date->toDateString())->get();

        if ($openings->isNotEmpty()) {
            $decision->addMessage('error', __('invoices.status_change.movement_date_must_follow_opening'));
            $openings->each(fn ($conflict) => $decision->addConflict($conflict));
        }
    }

    /**
     * Validate that related invoices have the correct status before changing an invoice's status.
     */
    private static function enforceInvoiceStatusRules(Invoice $invoice, array $productIds, InvoiceStatus $nextStatus): Collection
    {
        $conflicts = collect();

        // Check for prior unapproved (BUY or SELL) invoices (soft rule - warning)
        if ($nextStatus->isApproved()) {
            $prior = self::findConflictingUnapprovedInvoices($invoice, $productIds);

            if ($prior->isNotEmpty()) {
                $conflicts->push([
                    'rule' => 'prior_unapproved_buy',
                    'invoices' => $prior,
                ]);
            }
        }

        // Check for subsequent approved invoices (hard rule - error).
        $subsequent = self::findConflictingInvoices($invoice, $productIds, $nextStatus);

        if ($subsequent->isNotEmpty()) {
            $conflicts->push([
                'rule' => 'subsequent_approved',
                'invoices' => $subsequent,
            ]);
        }

        return $conflicts;
    }

    /**
     * Keep the stock snapshots (quantity_at) right when a SELL is approved or unapproved
     * before later approved SELL invoices of the same products.
     *
     * syncInvoiceItems stores the current stock as quantity_at, which is the stock after the
     * later sales. The approved SELL gets back the stock at its own date, and the later sales'
     * snapshots move by this invoice's quantity.
     */
    private static function shiftLaterSellSnapshots(Invoice $invoice, bool $approving): void
    {
        if ($invoice->invoice_type !== InvoiceType::SELL) {
            return;
        }

        $invoice->loadMissing('items');

        foreach ($invoice->items->where('itemable_type', Product::class) as $item) {
            $laterItems = InvoiceItem::where('itemable_type', Product::class)
                ->where('itemable_id', $item->itemable_id)
                ->whereHas('invoice', fn ($q) => $q->withoutGlobalScopes()
                    ->where('fiscal_year_id', $invoice->fiscal_year_id)
                    ->whereKeyNot($invoice->id)
                    ->where('invoice_type', InvoiceType::SELL)
                    ->where('status', InvoiceStatus::APPROVED)
                    ->where(fn ($q) => $q->where('date', '>', $invoice->date)
                        ->orWhere(fn ($sub) => $sub->where('date', $invoice->date)->where('id', '>', $invoice->id))))
                ->get();

            if ($laterItems->isEmpty()) {
                continue;
            }

            $quantity = (float) $item->quantity;

            if ($approving) {
                $item->update(['quantity_at' => (float) $item->quantity_at + (float) $laterItems->sum('quantity')]);
            }

            foreach ($laterItems as $laterItem) {
                $laterItem->update(['quantity_at' => (float) $laterItem->quantity_at + ($approving ? -$quantity : $quantity)]);
            }
        }
    }

    private static function isOpeningReactivation(Invoice $invoice, InvoiceStatus $nextStatus): bool
    {
        // Group reversal can retain funded transfers. Replaying the remaining opening
        // history before reapproval checks that those transfers are still funded.
        return $invoice->invoice_type->isBeginningInventory()
            && $invoice->status->isApprovedInactive() && $nextStatus->isApproved();
    }

    private static function hasLaterWarehouseTransfer(Invoice $invoice, array $productIds, array $reviewedTransferIds = []): bool
    {
        $postedAt = $invoice->document?->created_at;
        $date = $invoice->date->toDateString();

        return WarehouseTransfer::withoutGlobalScopes()
            ->where('fiscal_year_id', $invoice->fiscal_year_id)
            ->whereIn('product_id', $productIds)
            ->whereNotIn('id', $reviewedTransferIds)
            ->where('is_active', true)
            ->where(function ($query) use ($date, $postedAt, $invoice) {
                $query->whereDate('transferred_at', '>', $date);
                if ($postedAt !== null && $invoice->document_id !== null) {
                    // The transfer records the last posted document, including same-second postings.
                    // Legacy same-second receipts may have supplied an outgoing invoice.
                    $outgoing = in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::INVENTORY_ADJUSTMENT], true);
                    $query->orWhere(WarehouseService::postedAfter($postedAt, fn ($same) => $same
                        ->where('last_document_id', '>=', $invoice->document_id)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('last_document_id')
                            ->when($outgoing, fn ($receipts) => $receipts->where('to_warehouse_id', '!=', $invoice->warehouse_id)))));
                }
            })->exists();
    }

    /**
     * Validate there are no related invoices that block changing the given invoice's status.
     *
     * @param  Invoice  $invoice  The invoice being checked (excluded from search)
     * @param  array<int>  $productIds  Product IDs to search for in related invoices
     * @param  array  $invoiceTypes  Invoice types to include in the search (e.g. BUY, SELL)
     * @param  InvoiceStatus  $nextStatus  Status value to change to
     *
     * @throws Exception If one or more related invoices are found that would prevent the status change
     */
    private static function findConflictingInvoices(Invoice $invoice, array $productIds, InvoiceStatus $nextStatus, ?array $invoiceTypes = []): Collection
    {
        if (empty($productIds)) {
            return collect();
        }

        $query = Invoice::query()->whereKeyNot($invoice->id)
            ->where(function ($q) use ($invoice) {
                $q->where('date', '>', $invoice->date)
                    ->orWhere(function ($sub) use ($invoice) {
                        $sub->where('date', $invoice->date)
                            ->where('id', '>', $invoice->id);
                    });
            });
        if (! empty($invoiceTypes)) {
            $query->whereIn('invoice_type', $invoiceTypes);
        }

        if (in_array($invoice->invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID], true) && $invoice->returned_invoice_id) {
            $query->where('id', '!=', $invoice->returned_invoice_id);
        }

        $query->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)
            ->whereIn('itemable_id', $productIds)
        )
            ->where('status', InvoiceStatus::APPROVED);

        // Return collection of invoices (no exception here)
        return $query->get(['id', 'invoice_type', 'number', 'date']);
    }

    private static function findConflictingUnapprovedInvoices(Invoice $invoice, array $productIds, ?array $invoiceTypes = []): Collection
    {

        if (empty($productIds)) {
            return collect();
        }

        $query = Invoice::whereKeyNot($invoice->id)
            ->where(function ($q) use ($invoice) {
                $q->where('date', '<', $invoice->date)
                    ->orWhere(function ($sub) use ($invoice) {
                        $sub->where('date', $invoice->date)
                            ->where('id', '<', $invoice->id);
                    });
            });
        if (! empty($invoiceTypes)) {
            $query->whereIn('invoice_type', $invoiceTypes);
        }
        $query->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)
            ->whereIn('itemable_id', $productIds)
        )
            ->where('status', '!=', InvoiceStatus::APPROVED);

        // Return collection of invoices (no exception here)
        return $query->get(['id', 'invoice_type', 'number', 'date']);
    }

    /**
     * Decide upon the invoice status change by aggregating rules and messages
     * Returns an InvoiceStatusDecision DTO with messages and conflicts
     */
    public static function decideInvoiceStatusChange(Invoice $invoice, array $productIds, $nextStatus, ?array $reversedConflictInvoiceIds = null, array $reviewedTransferIds = []): InvoiceStatusDecision
    {
        $decision = new InvoiceStatusDecision;

        self::checkBeginningInventoryOrder($invoice, $nextStatus, $decision, $reviewedTransferIds);

        if (self::hasLaterWarehouseTransfer($invoice, $productIds, $reviewedTransferIds)
            && ! self::isOpeningReactivation($invoice, $nextStatus)) {
            $decision->addMessage('error', __('The invoice has subsequent warehouse transfers.'));
        }

        if ($invoice->invoice_type->isBeginningInventory()) {
            return $decision;
        }

        self::checkReturnInvoiceRelationForStatusChange($invoice, $nextStatus, $decision, $reversedConflictInvoiceIds);

        if (in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true) && $nextStatus->isApproved()) {
            self::checkProductsQuantityForStatusChange($invoice, $productIds, $decision);
        }

        $conflictGroups = self::enforceInvoiceStatusRules($invoice, $productIds, $nextStatus);

        foreach ($conflictGroups as $group) {
            $rule = $group['rule'];
            $invoices = $group['invoices'];

            self::addInvoiceDependencyMessage($decision, $rule, $invoices);
        }

        if ($nextStatus->isApproved()) {
            if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT
                && app(InventoryAdjustmentService::class)->hasValuationRoundingDifference($invoice)) {
                $decision->addMessage('warning', __('Average cost rounding may cause a small difference in inventory value.'));
            }

            self::checkAncillaryCostsForStatusChange($invoice, $decision);
        }

        return $decision;
    }

    public static function addInvoiceDependencyMessage(InvoiceStatusDecision $decision, string $rule, Collection $invoices): void
    {
        if ($invoices->isEmpty()) {
            return;
        }

        $invoiceList = $invoices->map(fn ($invoice) => $invoice->invoice_type->valueName().': '.$invoice->number)->implode(', ');
        $subsequent = $rule === 'subsequent_approved';
        $message = $subsequent ? 'invoices.status_change.blocked_by_subsequent' : 'invoices.status_change.prior_unapproved';
        $decision->addMessage($subsequent ? 'error' : 'warning', __($message, ['invoices' => $invoiceList]));
        $invoices->each(fn ($invoice) => $decision->addConflict($invoice));
    }

    private static function checkReturnInvoiceRelationForStatusChange(Invoice $invoice, InvoiceStatus $nextStatus, InvoiceStatusDecision $decision, ?array $reversedConflictInvoiceIds): void
    {
        if (in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::SELL], true) && $nextStatus->isUnapproved()) {
            $linkedInvoices = Invoice::where('returned_invoice_id', $invoice->id)
                // A concurrent return approval may have posted after the group was collected.
                ->when($reversedConflictInvoiceIds !== null, fn ($query) => $query->lockForUpdate())
                ->whereIn('status', [InvoiceStatus::APPROVED, InvoiceStatus::APPROVED_INACTIVE])
                ->get();
            foreach ($linkedInvoices as $linkedInvoice) {
                if ($reversedConflictInvoiceIds !== null) {
                    $hasPosting = $linkedInvoice->status->isApproved() || $linkedInvoice->document_id !== null;
                    if (! $hasPosting || in_array($linkedInvoice->id, $reversedConflictInvoiceIds, true)) {
                        continue;
                    }
                }

                $decision->addMessage('error', __('invoices.status_change.blocked_by_return_invoice', [
                    'invoice' => $linkedInvoice->number,
                ]));
                $decision->addConflict($linkedInvoice);
            }

            return;
        }

        if (! in_array($invoice->invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID], true)) {
            return;
        }

        $originalInvoice = $invoice->getReturnedInvoice();
        if (! $originalInvoice) {
            $decision->addMessage($invoice->invoice_type->isVoid() && $nextStatus->isApproved() ? 'error' : 'warning', __('Returned invoice is not linked to any original invoice (:invoice)', [
                'invoice' => $invoice->number,
            ]));

            return;
        }

        if ($nextStatus->isApproved() && $invoice->transferred_from_invoice_id !== null
            && (! $originalInvoice->status->isApproved() || ! $originalInvoice->document_id)) {
            $decision->addMessage('error', __('The original invoice must be approved in the target fiscal year.'));
            $decision->addConflict($originalInvoice);

            return;
        }

        if ($nextStatus->isApproved() && self::hasInactiveOriginalSale($invoice, $originalInvoice)) {
            $decision->addMessage('error', __('invoices.status_change.original_sale_must_be_approved'));
            $decision->addConflict($originalInvoice);

            return;
        }

        if ($nextStatus->isApproved() && ($invoice->transferred_from_invoice_id !== null || $invoice->isSentToMoadian())) {
            // The destination may already have posted adjustments against the linked original.
            if ($invoice->invoice_type->isVoid()) {
                $otherVoid = Invoice::where('returned_invoice_id', $originalInvoice->id)
                    ->where('invoice_type', InvoiceType::VOID)
                    ->whereNot('id', $invoice->id)
                    ->exists();
                if ($otherVoid || $originalInvoice->getReturnInvoice()->isNotEmpty()) {
                    $decision->addMessage('error', __('Invoice has voided already.'));
                    $decision->addConflict($originalInvoice);
                }
            } else {
                $postedReturns = Invoice::where('returned_invoice_id', $originalInvoice->id)
                    ->whereNot('id', $invoice->id)
                    ->whereNot('invoice_type', InvoiceType::VOID)
                    ->whereIn('status', [InvoiceStatus::APPROVED, InvoiceStatus::APPROVED_INACTIVE])
                    ->with('items')
                    ->get();
                if ($originalInvoice->voidInvoice()->exists()) {
                    $decision->addMessage('error', __('Invoice has voided already.'));
                    $decision->addConflict($originalInvoice);
                }
                $invoice->loadMissing('items');
                foreach ($originalInvoice->items as $item) {
                    $sameItem = fn ($line) => $line->itemable_type === $item->itemable_type && $line->itemable_id === $item->itemable_id;
                    $returned = $invoice->items->filter($sameItem)->sum('quantity')
                        + $postedReturns->flatMap->items->filter($sameItem)->sum('quantity');
                    if ($returned > $item->quantity) {
                        $decision->addMessage('error', __('The addition quantity for this item and its last returned invoice items cannot exceed the original invoice quantity of :quantity.', ['quantity' => $item->quantity]));
                        $decision->addConflict($originalInvoice);
                    }
                }
            }
        }

        $originalDateIsAfterReturnDate = $originalInvoice->date !== null && $invoice->date !== null
            ? strtotime((string) $originalInvoice->date) > strtotime((string) $invoice->date) : false;

        if ($originalDateIsAfterReturnDate) {
            $decision->addMessage('error', __('Original invoice (:invoice) date is after return invoice date. Return invoice cannot be before its original invoice.', [
                'invoice' => $originalInvoice->number,
            ]));
            $decision->addConflict($originalInvoice);

            return;
        }

        if ($invoice->invoice_type->isVoid()) {
            $decision->addMessage('warning', __('Void invoice is linked to original invoice (:invoice)', [
                'invoice' => $originalInvoice->number,
            ]));
            $decision->addConflict($originalInvoice);

            if (! $originalInvoice->status->isApproved() || ($nextStatus->isApproved() && ! $originalInvoice->document)) {
                $decision->addMessage('error', __('Voided invoice is not approved', [
                    'invoice' => $originalInvoice->number,
                ]));
            }

            return;
        }

        $decision->addMessage('warning', __('Return invoice is linked to original invoice (:invoice)', [
            'invoice' => $originalInvoice->number,
        ]));
        $decision->addConflict($originalInvoice);
    }

    private static function hasInactiveOriginalSale(Invoice $invoice, ?Invoice $originalInvoice): bool
    {
        return $invoice->invoice_type === InvoiceType::RETURN_SELL
            && $originalInvoice?->invoice_type === InvoiceType::SELL
            && (! $originalInvoice->status->isApproved() || $originalInvoice->document_id === null);
    }

    private static function assertOriginalSaleIsActive(Invoice $invoice): void
    {
        if ($invoice->invoice_type !== InvoiceType::RETURN_SELL || $invoice->returned_invoice_id === null) {
            return;
        }

        $originalInvoice = $invoice->returnedInvoice()->lockForUpdate()->first();
        if (self::hasInactiveOriginalSale($invoice, $originalInvoice)) {
            throw ValidationException::withMessages([
                'invoice' => __('invoices.status_change.original_sale_must_be_approved'),
            ]);
        }
    }

    private static function lockOriginalInvoiceBeforeReturn(Invoice $invoice): void
    {
        if (! in_array($invoice->invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID], true)
            || $invoice->returned_invoice_id === null) {
            return;
        }

        Invoice::withoutGlobalScopes()->whereKey($invoice->returned_invoice_id)->lockForUpdate()->first();
    }

    public static function getChangeStatusDecision(Invoice $invoice, $nextStatus): InvoiceStatusDecision
    {
        return self::evaluateStatusChange($invoice, $nextStatus);
    }

    private static function evaluateStatusChange(Invoice $invoice, InvoiceStatus|string $nextStatus, ?array $reversedConflictInvoiceIds = null): InvoiceStatusDecision
    {
        $nextStatus = $nextStatus instanceof InvoiceStatus ? $nextStatus : InvoiceStatus::fromName($nextStatus);

        if ($nextStatus->isApproved() && $invoice->status->isApproved() && $invoice->document_id !== null) {
            return new InvoiceStatusDecision;
        }

        $productIds = self::getProductIdsFromInvoice($invoice);

        if ($reversedConflictInvoiceIds === null && $invoice->isSentToMoadian() && ! $nextStatus->isApproved()) {
            $decision = new InvoiceStatusDecision;
            $decision->addMessage('error', __('The status of invoices sent to Moadian cannot be changed here.'));

            return $decision;
        }

        if ($nextStatus->isApprovedInactive()) {
            if (! $invoice->status->isApproved() || $invoice->postedPayments()->exists()) {
                $decision = new InvoiceStatusDecision;
                $decision->addMessage('error', __('Invalid status action.'));

                return $decision;
            }

            // Apply the same return, dependency and opening rules as reversal.
            $nextStatus = InvoiceStatus::UNAPPROVED;
        }

        return self::decideInvoiceStatusChange($invoice, $productIds, $nextStatus, $reversedConflictInvoiceIds);
    }

    public static function notAllowedInvoiceForAncillaryCosts(Invoice $invoice, array $productIds): array
    {
        if (! $invoice->status->isApproved()) {
            return [];
        }

        $invoices = Invoice::where('date', '>=', $invoice->date)
            ->whereHas('items', function ($query) use ($productIds) {
                $query->where('itemable_type', Product::class)
                    ->whereIn('itemable_id', $productIds);
            })->get();

        return $invoices->filter(fn ($inv) => ! self::getChangeStatusValidation($inv)->canProceed)->values()->all();
    }

    public static function getUnapprovedSellPriorInvoices(array $productIds, string $date, int $invoiceNumber, ?Invoice $excludeInvoice = null): array
    {
        if (empty($productIds)) {
            return [];
        }

        $query = Invoice::whereIn('invoice_type', [InvoiceType::SELL, InvoiceType::RETURN_BUY])
            ->where('status', '!=', InvoiceStatus::APPROVED)
            ->where(function ($q) use ($date, $invoiceNumber) {
                $q->where('date', '<', $date)
                    ->orWhere(function ($sub) use ($date, $invoiceNumber) {
                        $sub->where('date', $date)
                            ->where('number', '<', $invoiceNumber);
                    });
            })
            ->whereHas('items', function ($query) use ($productIds) {
                $query->whereIn('itemable_id', $productIds)
                    ->where('itemable_type', Product::class);
            });

        if ($excludeInvoice) {
            $query->where('id', '!=', $excludeInvoice->id);
        }

        return $query->get(['id', 'invoice_type', 'number'])->toArray();
    }

    private static function checkProductsQuantityForStatusChange(Invoice $invoice, array $productIds, InvoiceStatusDecision $decision): void
    {
        $conflictGroups = self::validateProductsQuantityForStatusChange($invoice, $productIds);
        $conflictsGroupedByRule = $conflictGroups->groupBy('rule');

        if ($conflictsGroupedByRule->has('oversell_allowed')) {
            $productsList = $conflictsGroupedByRule->get('oversell_allowed');

            $decision->addMessage('warning', __('product_oversell_allowed'));
            foreach ($productsList as $product) {
                $decision->addConflict($product['product']);
            }
        }

        if ($conflictsGroupedByRule->has('insufficient_quantity')) {
            $productsList = $conflictsGroupedByRule->get('insufficient_quantity');

            $decision->addMessage('error', __('insufficient_quantity_for_product'));
            foreach ($productsList as $product) {
                $productsList->each(fn ($product) => $decision->addConflict($product['product']));
            }
        }
    }

    private static function validateProductsQuantityForStatusChange(Invoice $invoice, array $productIds): Collection
    {
        $errors = collect();

        $products = Product::whereIn('id', $productIds)->get();

        foreach ($products as $product) {
            if ($invoice->status->isApproved()) {
                continue;
            }

            $invoiceItem = $invoice->items->firstWhere('itemable_id', $product->id);

            if (! $invoiceItem) {
                continue;
            }

            $requiredQuantity = $invoiceItem->quantity;
            $availableQuantity = (float) WarehouseProductStock::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $invoiceItem->invoice->warehouse_id)
                ->value('quantity');

            if ($availableQuantity < $requiredQuantity) {
                if ($product->oversell) {
                    $errors->push([
                        'rule' => 'oversell_allowed',
                        'product' => $product,
                    ]);
                } else {
                    $errors->push([
                        'rule' => 'insufficient_quantity',
                        'product' => $product,
                        'required' => $requiredQuantity,
                    ]);
                }
            }
        }

        return $errors;
    }

    private static function checkAncillaryCostsForStatusChange(Invoice $invoice, InvoiceStatusDecision $decision): void
    {
        $conflictsAncillaryCosts = self::enforceAncillaryCostsStatusRules($invoice);
        foreach ($conflictsAncillaryCosts as $group) {
            $rule = $group['rule'];
            $ancillaryCosts = $group['ancillary_costs'];

            $ancillaryCostList = $ancillaryCosts->map(fn ($ac) => 'ID '.$ac->id.' (Invoice ID: '.$ac->invoice_id.', Status: '.$ac->status->valueName().')')->implode(', ');

            if ($rule === 'subsequent_ancillary_cost_approved') {
                $decision->addMessage('error', __('invoices.status_change.blocked_by_subsequent_ancillary_cost_approved', ['ancillary_costs' => $ancillaryCostList]));
                $ancillaryCosts->each(fn ($ac) => $decision->addConflict($ac));
            }

            if ($rule === 'prior_ancillary_cost_unapproved') {
                $decision->addMessage('warning', __('invoices.status_change.prior_ancillary_cost_unapproved', ['ancillary_costs' => $ancillaryCostList]));
                $ancillaryCosts->each(fn ($ac) => $decision->addConflict($ac));
            }
        }
    }

    private static function enforceAncillaryCostsStatusRules(Invoice $invoice): Collection
    {
        $errors = collect();
        $productIds = self::getProductIdsFromInvoice($invoice);

        if ($invoice->ancillaryCosts->isEmpty()) {
            $ancillaryCosts = self::findConflictingUnapprovedAncillaryCostsForInvoiceWithNoAncillaryCosts($invoice, $productIds);
            if ($ancillaryCosts->isNotEmpty()) {
                $errors->push([
                    'rule' => 'prior_ancillary_cost_unapproved',
                    'ancillary_costs' => $ancillaryCosts,
                ]);

                return $errors;
            }
        }

        $prior = self::findConflictingUnapprovedAncillaryCosts($invoice, $productIds);
        if ($prior->isNotEmpty()) {
            $errors->push([
                'rule' => 'prior_ancillary_cost_unapproved',
                'ancillary_costs' => $prior,
            ]);
        }

        $subsequent = self::findConflictingApprovedAncillaryCosts($invoice, $productIds);
        if ($subsequent->isNotEmpty()) {
            $errors->push([
                'rule' => 'subsequent_ancillary_cost_approved',
                'ancillary_costs' => $subsequent,
            ]);
        }

        return $errors;
    }

    private static function findConflictingUnapprovedAncillaryCostsForInvoiceWithNoAncillaryCosts(Invoice $invoice, array $productIds): Collection
    {
        return AncillaryCost::where('status', '!=', InvoiceStatus::APPROVED)
            ->whereHas('items', function ($q) use ($productIds) {
                $q->whereIn('product_id', $productIds);
            })->whereHas('invoice', function ($q) use ($invoice) {
                $q->where('date', '<', $invoice->date)->orWhere(function ($sub) use ($invoice) {
                    $sub->where('date', $invoice->date)->where('id', '<', $invoice->id);
                });
            })->get();
    }

    private static function findConflictingUnapprovedAncillaryCosts(Invoice $invoice, array $productIds): Collection
    {
        return AncillaryCost::where('status', '!=', InvoiceStatus::APPROVED)
            ->whereNotIn('id', $invoice->ancillaryCosts->pluck('id')->toArray())
            ->whereHas('items', function ($q) use ($productIds) {
                $q->whereIn('product_id', $productIds);
            })->whereHas('invoice', function ($q) use ($invoice) {
                $q->where('date', '<', $invoice->date)->orWhere(function ($sub) use ($invoice) {
                    $sub->where('date', $invoice->date)->where('id', '<', $invoice->id);
                });
            })->get(['id', 'invoice_id', 'status', 'type']);
    }

    private static function findConflictingApprovedAncillaryCosts(Invoice $invoice, array $productIds): Collection
    {
        return AncillaryCost::where('status', InvoiceStatus::APPROVED)
            ->whereNotIn('id', $invoice->ancillaryCosts->pluck('id')->toArray())
            ->whereHas('items', function ($q) use ($productIds) {
                $q->whereIn('product_id', $productIds);
            })->whereHas('invoice', function ($q) use ($invoice) {
                $q->where('date', '>', $invoice->date)->orWhere(function ($sub) use ($invoice) {
                    $sub->where('date', $invoice->date)->where('id', '>', $invoice->id);
                });
            })->get(['id', 'invoice_id', 'status', 'type']);
    }

    // ================================
    // Form Data Transformation Methods
    // ================================

    /**
     * Extract invoice data from validated form input
     */
    public static function extractInvoiceData(array $validated): array
    {
        $data = [
            'title' => $validated['title'],
            'date' => $validated['date'],
            'invoice_type' => InvoiceType::fromName($validated['invoice_type']),
            'customer_id' => $validated['customer_id'] ?? null,
            'warehouse_id' => $validated['warehouse_id'],
            'returned_invoice_id' => $validated['returned_invoice_id'] ?? null,
            'document_number' => $validated['document_number'] ?? null,
            'number' => $validated['invoice_number'],
            'subtraction' => $validated['subtractions'] ?? 0,
            'invoice_id' => $validated['invoice_id'] ?? null,
            'description' => $validated['description'] ?? null,
        ];

        if (array_key_exists('external_reference_id', $validated)) {
            $externalReferenceId = trim((string) ($validated['external_reference_id'] ?? ''));
            $data['external_reference_id'] = $externalReferenceId !== '' ? $externalReferenceId : null;
        }

        return $data;
    }

    /**
     * Map form transactions to invoice items array
     */
    public static function mapTransactionsToItems(array $transactions, bool $vatIsValue = false): array
    {
        return collect($transactions)->map(fn ($t, $i) => [
            'transaction_index' => $i,
            'itemable_id' => $t['item_id'],
            'itemable_type' => $t['item_type'],
            'quantity' => $t['quantity'] ?? 1,
            'description' => $t['desc'] ?? null,
            'discount' => $t['discount'] ?? 0,
            'vat' => $t['vat'] ?? 0,
            'vat_is_value' => $vatIsValue,
            'unit' => $t['unit'] ?? 0,
            'total' => $t['total'] ?? 0,
            'warehouse_id' => null,
        ])->toArray();
    }

    /**
     * Prepare transactions for view (create/edit form)
     */
    public static function prepareTransactions(?Invoice $source = null, string $mode = 'create'): Collection
    {
        $oldTransactions = old('transactions');
        if (is_array($oldTransactions) && $oldTransactions !== []) {
            return self::prepareFromOldInput($oldTransactions);
        }

        if ($mode === 'edit' && $source instanceof Invoice) {
            return self::prepareFromInvoice($source);
        }

        return self::getEmptyTransaction();
    }

    /**
     * Restore transactions from old form input
     */
    private static function prepareFromOldInput(array $transactions): Collection
    {
        return collect($transactions)->filter(fn ($row) => is_array($row))->values()->map(function ($transaction, $index) {
            $itemId = $transaction['item_id'] ?? '';
            [$type, $id] = isset($transaction['item_type'])
                ? [$transaction['item_type'], $itemId]
                : array_pad(explode('-', is_scalar($itemId) ? (string) $itemId : '', 2), 2, null);

            $item = null;
            if ((is_int($id) || is_string($id)) && ctype_digit((string) $id)) {
                $item = match ($type) {
                    'product', Product::class => Product::find($id),
                    'service', Service::class => Service::find($id),
                    default => null,
                };
            }

            return [
                'id' => $index + 1,
                'transaction_id' => $transaction['transaction_id'] ?? null,
                'inventory_subject_id' => $item instanceof Product ? $item->inventory_subject_id : ($item?->subject_id ?? null),
                'desc' => $transaction['desc'] ?? null,
                'quantity' => $transaction['quantity'] ?? 1,
                'unit' => $transaction['unit'] ?? null,
                'off' => $transaction['off'] ?? $transaction['discount'] ?? null,
                'vat' => $transaction['vat'] ?? null,
                'total' => $transaction['total'] ?? null,
                'subject' => $item?->name,
                'product_id' => $item instanceof Product ? $item->id : null,
                'service_id' => $item instanceof Service ? $item->id : null,
            ];
        });
    }

    /**
     * Prepare transactions from existing invoice for edit form
     */
    private static function prepareFromInvoice(Invoice $invoice): Collection
    {
        return $invoice->items->map(function ($item, $index) {
            $isProduct = isset($item->itemable->inventory_subject_id);

            return [
                'id' => $index + 1,
                'transaction_id' => $item->transaction_id,
                'desc' => $item->description,
                'quantity' => $item->quantity,
                'unit' => $item->unit_price,
                'off' => $item->discount,
                'vat' => $item->vat,
                'total' => $item->amount,
                'inventory_subject_id' => $item->itemable->inventory_subject_id ?? $item->itemable->subject_id ?? null,
                'subject' => $item->itemable->name ?? null,
                'product_id' => $isProduct ? $item->itemable->id : null,
                'service_id' => $isProduct ? null : $item->itemable->id,
            ];
        });
    }

    /**
     * Get empty transaction structure for new invoice form
     */
    public static function getEmptyTransaction(): Collection
    {
        return collect([[
            'id' => 1,
            'transaction_id' => null,
            'inventory_subject_id' => null,
            'subject' => null,
            'desc' => null,
            'quantity' => 1,
            'unit' => null,
            'off' => null,
            'vat' => null,
            'total' => null,
            'product_id' => null,
            'service_id' => null,
        ]]);
    }

    public function validateVoidingInvoice(Invoice $invoice, ?string $date = null): InvoiceStatusDecision
    {
        $decision = new InvoiceStatusDecision;

        if ($invoice->voidInvoice()->exists()) {
            $decision->addMessage('error', __('Invoice has voided already.'));
        }

        if (! $invoice->status->isApproved()) {
            $decision->addMessage('error', __('Invoice must be approved before voiding.'));
        }

        if ($invoice->invoice_type !== InvoiceType::SELL) {
            $decision->addMessage('error', __('Only sell invoices are eligible for voiding.'));
        }

        if ($invoice->getReturnInvoice()->isNotEmpty()) {
            $decision->addMessage('error', __('Only sales invoices that have not been returned are eligible for voiding.'));
        }

        if ($date !== null) {
            if (strtotime($date) < strtotime($invoice->date)) {
                $decision->addMessage('error', __('Void invoice date cannot be earlier than the invoice date.'));
            }
        }

        return $decision;
    }

    public function updateVoidMetadata(Invoice $invoice, string $date, string $number, ?string $title, bool $numberOrderConfirmed, ?int $warehouseId = null, ?string $editVersion = null): ?string
    {
        $requiresPostingLock = $invoice->status->isApproved()
            || $invoice->voidedInvoice()->where('invoice_type', InvoiceType::SELL)->whereNull('warehouse_id')->exists();

        return DB::transaction(function () use ($invoice, $date, $number, $title, $numberOrderConfirmed, $warehouseId, $editVersion, $requiresPostingLock): ?string {
            $fiscalYear = FiscalYear::withoutGlobalScopes()->whereKey($invoice->fiscal_year_id)->sharedLock()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
            if ($requiresPostingLock) {
                FiscalYearOperationLockService::lockInventoryPostingScope((int) $invoice->fiscal_year_id);
            }
            // Approval also locks the original sale before the void.
            $sale = $invoice->voidedInvoice()->where('invoice_type', InvoiceType::SELL)->lockForUpdate()->first();
            $invoice = Invoice::query()->where('invoice_type', InvoiceType::VOID)->lockForUpdate()->findOrFail($invoice->id);
            // A draft may have been approved while waiting for its row lock. Reload rather than acquire the posting lock out of order.
            if (! $requiresPostingLock && ($invoice->status->isApproved() || ($sale !== null && $sale->warehouse_id === null))) {
                throw ValidationException::withMessages(['invoice' => __('The invoice has changed. Reload it before editing.')]);
            }
            if ($editVersion !== null && ! hash_equals($editVersion, self::editVersion($invoice))) {
                throw ValidationException::withMessages(['invoice' => __('The invoice has changed. Reload it before editing.')]);
            }
            if ($invoice->isSentToMoadian() && ! self::canEditSentToMoadian($invoice, auth()->user())) {
                abort(403);
            }
            $warehouseId ??= (int) $invoice->warehouse_id;

            $dateChanged = $date !== $invoice->date->toDateString();
            $numberChanged = $number !== InvoiceNumberService::decimalNumber($invoice->number);
            $warehouseChanged = $warehouseId !== (int) $invoice->warehouse_id;
            Warehouse::query()->whereKey($warehouseId)->where('fiscal_year_id', $invoice->fiscal_year_id)->firstOrFail();

            if ($numberChanged && ($message = MoadianService::invoiceSerialError($number)) !== null) {
                throw ValidationException::withMessages(['invoice_number' => $message]);
            }

            if ($dateChanged) {
                [$start, $end] = $fiscalYear->range();
                if ($date < $start->toDateString() || $date > $end->toDateString()) {
                    throw ValidationException::withMessages(['date' => __('Provide an invoice date within the selected fiscal year.')]);
                }
            }

            if ($dateChanged || $numberChanged) {
                if ($sale === null || $date < $sale->date->toDateString()) {
                    throw ValidationException::withMessages([
                        'date' => $sale === null ? __('Voided invoice is not approved') : __('Void invoice date cannot be earlier than the invoice date.'),
                    ]);
                }

                if ($dateChanged) {
                    $this->ensureVoidDatePreservesInventoryOrder($invoice, $date);
                }

                $numbers = app(InvoiceNumberService::class);
                $fiscalYearId = (int) $invoice->fiscal_year_id;
                if ($numberChanged && $numbers->numberIsTaken(InvoiceType::VOID, $number, $fiscalYearId, $sale->id)) {
                    throw ValidationException::withMessages([
                        'invoice_number' => trans('validation.unique', ['attribute' => __('Invoice Number')]),
                    ]);
                }

                $conflict = $numbers->orderConflict(InvoiceType::VOID, $number, $date, $fiscalYearId, $invoice->id, $sale->id);
                if ($conflict?->type === 'error') {
                    throw ValidationException::withMessages(['invoice_number' => $conflict->text]);
                }
                if ($conflict?->type === 'warning' && ! $numberOrderConfirmed) {
                    return $conflict->text;
                }
            }

            if (($dateChanged || $warehouseChanged) && $invoice->status->isApproved()) {
                $productIds = self::getProductIdsFromInvoice($invoice);
                $replacement = clone $invoice;
                $replacement->date = $date;
                if (self::hasLaterWarehouseTransfer($invoice, $productIds)
                    || self::hasLaterWarehouseTransfer($replacement, $productIds)) {
                    throw ValidationException::withMessages(['invoice' => __('The invoice has subsequent warehouse transfers.')]);
                }
                if (self::findConflictingInvoices($invoice, $productIds, InvoiceStatus::APPROVED)->isNotEmpty()) {
                    throw ValidationException::withMessages(['invoice' => __('invoices.status_change.blocked_by_subsequent', ['invoices' => ''])]);
                }
            }

            $originalVoid = clone $invoice;
            $invoice->fill(['date' => $date, 'title' => $title, 'warehouse_id' => $warehouseId]);
            if ($numberChanged) {
                $invoice->number = $number;
            }
            $invoice->save();
            if ($sale !== null && $sale->warehouse_id === null) {
                ProductService::assignWarehouseToLegacySale($sale, $invoice, $originalVoid);
            } elseif ($warehouseChanged && $invoice->status->isApproved()) {
                ProductService::replaceSalesReturnStock($originalVoid, $invoice);
            }
            $invoice->document?->update(['date' => $date, 'title' => self::voidDocumentTitle($invoice)]);

            return null;
        }, 5);
    }

    private function ensureVoidDatePreservesInventoryOrder(Invoice $invoice, string $date): void
    {
        $productIds = self::getProductIdsFromInvoice($invoice);
        if ($productIds === []) {
            return;
        }

        $currentDate = $invoice->date->toDateString();
        $earlier = min($currentDate, $date);
        $later = max($currentDate, $date);
        $invoiceId = $invoice->id;

        // Stock and costing replay sort same-day invoices by ID.
        $crossedInvoice = Invoice::query()
            ->where('status', InvoiceStatus::APPROVED)
            ->where(fn ($query) => $query->whereDate('date', '>', $earlier)
                ->orWhere(fn ($sameDay) => $sameDay->whereDate('date', $earlier)->where('id', '>', $invoiceId)))
            ->where(fn ($query) => $query->whereDate('date', '<', $later)
                ->orWhere(fn ($sameDay) => $sameDay->whereDate('date', $later)->where('id', '<', $invoiceId)))
            ->whereHas('items', fn ($items) => $items->where('itemable_type', Product::class)->whereIn('itemable_id', $productIds))
            ->exists();

        if ($crossedInvoice || $this->crossesWarehouseTransfer($invoice, $productIds, $earlier, $later)) {
            throw ValidationException::withMessages([
                'date' => __('The void invoice date cannot be moved across a recorded inventory movement for any of its products.'),
            ]);
        }
    }

    private function crossesWarehouseTransfer(Invoice $invoice, array $productIds, string $earlier, string $later): bool
    {
        // A transfer records the day only. Lock the same stock rows as warehouse transfers before checking.
        $warehouseId = $invoice->warehouse_id;
        WarehouseProductStock::query()
            ->whereIn('product_id', $productIds)
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->orderBy('product_id')->orderBy('warehouse_id')
            ->lockForUpdate()->get(['id']);

        return WarehouseTransfer::query()->where('is_active', true)
            ->whereIn('product_id', $productIds)
            ->whereDate('transferred_at', '>=', $earlier)
            ->whereDate('transferred_at', '<=', $later)
            ->when($warehouseId, fn ($query) => $query->where(fn ($warehouses) => $warehouses
                ->where('from_warehouse_id', $warehouseId)->orWhere('to_warehouse_id', $warehouseId)))
            ->lockForUpdate()->first(['id']) !== null;
    }

    private static function voidDocumentTitle(Invoice $invoice): string
    {
        $number = rtrim(rtrim(InvoiceNumberService::decimalNumber($invoice->number), '0'), '.');

        return mb_substr(__('For Void').' '.($invoice->title ?? (__('Invoice #').$number)), 0, 255);
    }

    public function voidInvoice(Invoice $invoice, User $user, string $date, float $number, ?int $warehouseId = null): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        $voidInvoice = null;

        FiscalYearOperationLockService::transaction((int) $invoice->fiscal_year_id, function () use ($invoice, $user, $date, $number, $warehouseId, &$voidInvoice) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $warehouseId ??= (int) $invoice->warehouse_id;
            Warehouse::query()->whereKey($warehouseId)->where('fiscal_year_id', $invoice->fiscal_year_id)->firstOrFail();
            $decision = $this->validateVoidingInvoice($invoice, $date);
            if (! $decision->hasErrors() && ! $invoice->document()->exists()) {
                $decision->addMessage('error', __('Invoice must be approved before voiding.'));
            }
            if ($decision->hasErrors()) {
                throw ValidationException::withMessages([
                    'invoice' => $decision->messages->where('type', 'error')->pluck('text')->all(),
                ]);
            }

            $voidInvoice = new Invoice;
            $voidInvoice->fill(collect($invoice)->except(['id', 'date', 'creator_id', 'document_id', 'number', 'status'])->toArray());
            $voidInvoice->status = InvoiceStatus::PENDING;
            $voidInvoice->creator_id = $user->id;
            $voidInvoice->date = $date;
            $voidInvoice->number = $number;
            $voidInvoice->invoice_type = InvoiceType::VOID;
            $voidInvoice->warehouse_id = $warehouseId;
            $voidInvoice->returned_invoice_id = $invoice->id; // Like a return sell invoice
            $voidInvoice->save();

            event(new VoidInvoiceCreated($invoice, $voidInvoice));

            $voidInvoice->items()->createMany(
                $invoice->items->map(fn ($item) => [
                    'itemable_type' => $item->itemable_type,
                    'itemable_id' => $item->itemable_id,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount' => $item->discount,
                    'cog_after' => $item->itemable_type === Product::class ? $item->cog_after : 0.0,
                    'quantity_at' => $item->itemable_type === Product::class ? $item->itemable->quantity : 0,
                    'price' => $item->price,
                    'vat' => $item->vat,
                    'amount' => $item->amount,
                    'description' => $item->description,
                ])->toArray()
            );

            $conflicts = self::findConflictingInvoices($voidInvoice, self::getProductIdsFromInvoice($voidInvoice), InvoiceStatus::APPROVED);
            if ($conflicts->isNotEmpty()) {
                throw ValidationException::withMessages(['invoice' => __('invoices.status_change.blocked_by_subsequent', ['invoices' => $conflicts->pluck('number')->implode(', ')])]);
            }
            $this->approveInvoice($voidInvoice, $user, $invoice->warehouse_id === null ? $invoice : null);
        }, attempts: 5);

        return [
            'invoice' => $voidInvoice,
            'document' => $voidInvoice?->document,
        ];
    }
}
