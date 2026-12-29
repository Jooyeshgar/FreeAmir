<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupActionService
{
    private const MAX_TRANSFER_BACKTRACKS = 32;

    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AncillaryCostService $ancillaryCostService,
        private readonly PaymentService $paymentService
    ) {}

    public function approveInactiveInvoices(bool $confirmInventoryAdjustments = false, ?string $previewedTransferIds = null): Collection
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        // Match status validation and inventory costing: date, then internal ID.
        $invoices = Invoice::where(function ($query) {
            $query->where('status', InvoiceStatus::APPROVED_INACTIVE)
                ->orWhereHas('ancillaryCosts', fn ($costs) => $costs->where('status', InvoiceStatus::APPROVED_INACTIVE));
        })->orderBy('date')->orderBy('id')->get();

        if ($invoices->contains(fn (Invoice $invoice) => $invoice->status->isApprovedInactive() && $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT)) {
            InventoryAdjustmentService::authorizeStatusChange(InvoiceStatus::APPROVED);
        }

        return DB::transaction(function () use ($invoices, $confirmInventoryAdjustments, $previewedTransferIds) {
            $transfers = auth()->user()?->canAny(['warehouses.transfer-activate', 'warehouses.*'])
                ? WarehouseService::transfersAwaitingActivation()->get()->toBase() : collect();
            if ($previewedTransferIds !== null && $previewedTransferIds !== $transfers->implode('id', ',')) {
                throw ValidationException::withMessages(['transfers' => __('Inactive warehouse transfers have changed. Review the list again before approving.')]);
            }

            $warehouse = app(WarehouseService::class);
            $failedStates = [];
            $backtracks = 0;
            $remaining = $this->restoreInvoices($invoices, 0, $transfers, $warehouse, $confirmInventoryAdjustments, $failedStates, $backtracks);
            if ($remaining instanceof ValidationException) {
                throw $remaining;
            }

            $this->activateAvailableTransfers($remaining, $warehouse);

            return $remaining;
        });
    }

    private function restoreInvoices(Collection $invoices, int $offset, Collection $transfers, WarehouseService $warehouse, bool $confirmInventoryAdjustments, array &$failedStates, int &$backtracks): Collection|ValidationException
    {
        for (; $offset < $invoices->count(); $offset++) {
            // Previous attempts may have refreshed the model before their savepoint rolled back.
            $invoice = $invoices[$offset]->fresh();
            if ($invoice->status->isApprovedInactive()) {
                $failure = $this->tryApproveInvoice($invoice, $confirmInventoryAdjustments);
                if ($failure !== null) {
                    $state = $offset.':'.$transfers->implode('id', ',');
                    if (isset($failedStates[$state])) {
                        return $failedStates[$state];
                    }

                    $suppliers = $this->supplyingTransfers($transfers, $invoice);
                    if (! $this->canCoverOutgoingInvoice($invoice, $suppliers)) {
                        return $failedStates[$state] = $failure;
                    }

                    foreach ($suppliers as $key => $transfer) {
                        if ($backtracks >= self::MAX_TRANSFER_BACKTRACKS) {
                            throw ValidationException::withMessages(['transfers' => __('Too many alternative warehouse transfer combinations. Activate the required transfers individually and try again.')]);
                        }
                        $result = null;
                        try {
                            $remaining = DB::transaction(function () use ($transfer, $transfers, $key, $warehouse, $invoices, $offset, $confirmInventoryAdjustments, &$failedStates, &$backtracks, &$result) {
                                if (! $this->tryActivateTransfer($transfer, $warehouse)) {
                                    return null;
                                }

                                // Keep this choice only if all remaining invoices can post.
                                $result = $this->restoreInvoices($invoices, $offset, $transfers->except($key), $warehouse, $confirmInventoryAdjustments, $failedStates, $backtracks);
                                if ($result instanceof ValidationException) {
                                    throw $result;
                                }

                                return $result;
                            });
                        } catch (ValidationException $exception) {
                            if ($exception !== $result) {
                                throw $exception;
                            }

                            $failure = $exception;
                            $backtracks++;

                            continue;
                        }

                        if ($remaining !== null) {
                            return $remaining;
                        }
                    }

                    return $failedStates[$state] = $failure;
                }
            }

            $this->restoreInvoiceRelations($invoice);
        }

        return $transfers;
    }

    private function tryApproveInvoice(Invoice $invoice, bool $confirmInventoryAdjustments): ?ValidationException
    {
        $decision = $this->invoiceService->getChangeStatusDecision($invoice, 'approved');
        if ($decision->hasErrors()) {
            return ValidationException::withMessages([
                'invoice' => [__('Invoice #:number cannot be approved because it has conflicts with: :conflicts', ['number' => $invoice->number, 'conflicts' => $decision->toText()])],
            ]);
        }

        try {
            $this->invoiceService->changeInvoiceStatus($invoice, 'approved', confirmInventoryAdjustment: $confirmInventoryAdjustments);
        } catch (ValidationException $exception) {
            // These postings roll back on a stock shortage, allowing a retry after a supplying transfer.
            if (! in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::INVENTORY_ADJUSTMENT], true)
                || $exception->errors() !== ['quantity' => [__('The source warehouse does not have enough stock.')]]) {
                throw $exception;
            }

            return $exception;
        }

        return null;
    }

    private function restoreInvoiceRelations(Invoice $invoice): void
    {
        // Restore costs before any legacy payments awaiting restoration.
        foreach ($invoice->ancillaryCosts()->where('status', InvoiceStatus::APPROVED_INACTIVE)->orderBy('date')->orderBy('id')->get() as $ancillaryCost) {
            $validation = $this->ancillaryCostService->getChangeStatusValidation($ancillaryCost);

            if (! $validation['allowed']) {
                $reason = $validation['reason'] ?? __('unknown reason');
                throw ValidationException::withMessages([
                    'ancillary_cost' => [__('Invoice #:invoice_number: Ancillary Cost #:id cannot be approved due to: :reason', ['invoice_number' => $invoice->number, 'id' => $ancillaryCost->id, 'reason' => $reason])],
                ]);
            }

            $this->ancillaryCostService->changeAncillaryCostStatus($ancillaryCost, 'approve');
        }

        foreach ($invoice->payments()->whereNull('document_id')->whereNull('cheque_id')->whereNotNull('invoice_unapproved_at')->get() as $payment) {
            $decision = $this->paymentService->createPaymentDocument(auth()->user(), $payment->fresh('invoice'));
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

    /** Even if every eligible receipt could activate, an outgoing invoice needs enough stock. */
    private function canCoverOutgoingInvoice(Invoice $invoice, Collection $suppliers): bool
    {
        if (! in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true)) {
            return true;
        }

        $items = $invoice->items->where('itemable_type', Product::class)->groupBy('itemable_id');
        $products = Product::whereIn('id', $items->keys())->get()->keyBy('id');
        $stocks = WarehouseProductStock::whereIn('product_id', $items->keys())
            ->where('warehouse_id', $invoice->warehouse_id)->pluck('quantity', 'product_id');

        foreach ($items as $productId => $lines) {
            if ($products->get($productId)?->oversell) {
                continue;
            }

            $receipts = $suppliers->where('product_id', $productId)
                ->where('to_warehouse_id', $invoice->warehouse_id)->sum('quantity');
            if (round((float) $stocks->get($productId, 0) + $receipts, 2) < round($lines->sum('quantity'), 2)) {
                return false;
            }
        }

        return true;
    }

    /** Trace potential supply chains backwards, retaining the original activation order. */
    private function supplyingTransfers(Collection $transfers, Invoice $invoice): Collection
    {
        $needed = [];
        foreach ($invoice->items->where('itemable_type', Product::class) as $item) {
            $needed[$item->itemable_id][$invoice->warehouse_id] = true;
        }

        $eligible = $transfers->filter(fn ($transfer) => $transfer->transferred_at->lte($invoice->date));
        do {
            $changed = false;
            foreach ($eligible as $transfer) {
                $product = $transfer->product_id;
                if (isset($needed[$product][$transfer->to_warehouse_id]) && ! isset($needed[$product][$transfer->from_warehouse_id])) {
                    $needed[$product][$transfer->from_warehouse_id] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        return $eligible->filter(fn ($transfer) => isset($needed[$transfer->product_id][$transfer->to_warehouse_id]));
    }

    private function activateAvailableTransfers(Collection $transfers, WarehouseService $warehouse): void
    {
        do {
            $activated = false;
            foreach ($transfers as $key => $transfer) {
                if ($this->tryActivateTransfer($transfer, $warehouse)) {
                    $transfers->forget($key);
                    $activated = true;

                    break;
                }
            }
        } while ($activated);
    }

    private function tryActivateTransfer(WarehouseTransfer $transfer, WarehouseService $warehouse): bool
    {
        $available = WarehouseProductStock::where('product_id', $transfer->product_id)
            ->where('warehouse_id', $transfer->from_warehouse_id)->value('quantity') ?? 0;
        if ((float) $available < (float) $transfer->quantity) {
            return false;
        }

        try {
            $warehouse->activateTransfer($transfer);
        } catch (ValidationException $exception) {
            if (! isset($exception->errors()['quantity'])) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    /**
     * Dependent invoices whose Moadian submissions will remain after deactivation in Amir.
     */
    public function sentDependentInvoices(Invoice $invoice, ?Collection $entries = null): Collection
    {
        return ($entries ?? $this->invoiceTransferConflicts($invoice))->whereInstanceOf(Invoice::class)->unique('id')
            ->filter(fn ($conflict) => $conflict->isNot($invoice) && $conflict->status->isApproved() && $conflict->isSentToMoadian())
            ->values();
    }

    public function inactivateDependentInvoices(Invoice $invoice): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        DB::transaction(function () use ($invoice) {
            $year = FiscalYear::lockForUpdate()->findOrFail($invoice->fiscal_year_id);
            app(FiscalYearMutationGuard::class)->ensureOpen($year);
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
            $invoice->load(['moadianHistories' => fn ($query) => $query->lockForUpdate()]);
            [$entries, $reviewedTransferIds] = $this->invoiceConflictBatch($invoice, lock: true);

            if ($reviewedTransferIds !== []) {
                if ($invoice->isSentToMoadian()) {
                    throw ValidationException::withMessages(['invoice' => __('The status of invoices sent to Moadian cannot be changed here.')]);
                }

                app(TransferConflictService::class)->inactivateEntries(
                    $entries, app(WarehouseService::class), $year, reviewedTransferIds: $reviewedTransferIds,
                );

                return;
            }

            // Reverse the approval order so later inventory movements are undone first.
            $sortedInvoices = $entries->whereInstanceOf(Invoice::class)->sortBy([
                ['date', 'desc'],
                ['id', 'desc'],
            ])->values()->all();

            if (collect($sortedInvoices)->contains('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)) {
                InvoiceService::lockExternalReferenceScope((int) $invoice->fiscal_year_id);
            }
            $lockedInvoices = collect();
            foreach ($sortedInvoices as $candidate) {
                // Match the status change's fiscal-year-before-invoice lock order for external references.
                if (! $candidate->invoice_type->isVoid() && $candidate->external_reference_id !== null) {
                    InvoiceService::lockExternalReferenceScope((int) $candidate->fiscal_year_id);
                }

                $conflictInvoice = Invoice::query()->lockForUpdate()->findOrFail($candidate->id);
                if ($conflictInvoice->status->isApproved()) {
                    $lockedInvoices->push($conflictInvoice);
                }
            }

            if ($lockedInvoices->contains('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)) {
                InventoryAdjustmentService::authorizeStatusChange(InvoiceStatus::UNAPPROVED);
            }

            $reversedInvoiceIds = [];
            foreach ($lockedInvoices as $conflictInvoice) {
                // First, unapprove all ancillary costs for this invoice
                foreach ($conflictInvoice->ancillaryCosts as $ancillaryCost) {
                    if ($ancillaryCost->status->isApproved()) {
                        $validation = $this->ancillaryCostService->getChangeStatusValidation($ancillaryCost);

                        if (! $validation['allowed']) {
                            $reason = $validation['reason'] ?? __('unknown reason');
                            throw ValidationException::withMessages([
                                'ancillary_cost' => [__('Cannot unapprove Ancillary Cost #:id of Invoice #:number because of: :reason', ['id' => $ancillaryCost->id, 'number' => $conflictInvoice->number, 'reason' => $reason])],
                            ]);
                        }

                        $this->ancillaryCostService->changeAncillaryCostStatus($ancillaryCost, 'unapprove');
                        $ancillaryCost->status = InvoiceStatus::APPROVED_INACTIVE;
                        $ancillaryCost->save();
                    }
                }

                // Then unapprove the invoice itself
                if ($conflictInvoice->is($invoice)) {
                    $this->invoiceService->changeInvoiceStatus($conflictInvoice, 'unapproved');
                } else {
                    $this->invoiceService->unapproveConflictDependent($conflictInvoice, $reversedInvoiceIds);
                }
                $conflictInvoice->status = InvoiceStatus::APPROVED_INACTIVE;
                $conflictInvoice->save();
                $reversedInvoiceIds[] = $conflictInvoice->id;
            }
        }, 5);
    }

    public function invoiceTransferConflicts(Invoice $invoice, bool $lock = false): Collection
    {
        return $this->invoiceConflictBatch($invoice, $lock)[0];
    }

    /** @return array{Collection, list<int>} Entries to reverse and IDs of transfers checked for shortages. */
    private function invoiceConflictBatch(Invoice $invoice, bool $lock): array
    {
        $service = app(TransferConflictService::class);
        $entries = collect();
        $processedInvoices = [];
        $pending = collect($this->getConflictingInvoices($invoice, $processedInvoices))
            ->filter(fn (Invoice $candidate) => $candidate->status->isApproved())->unique('id')->values();
        if (! WarehouseTransfer::where('is_active', true)->exists()) {
            return [$pending, []];
        }

        $candidates = $pending->flatMap(fn (Invoice $entry) => $service->dependentTransfers($entry, $lock)->all());
        if ($candidates->isEmpty()) {
            return [$pending, []];
        }

        $initialIds = $pending->pluck('id')->flip();
        $seen = [];
        while ($pending->isNotEmpty()) {
            $entry = $pending->shift();
            $key = $entry::class.':'.$entry->id;
            if ($entries->has($key)) {
                continue;
            }
            $seen[$entry::class][] = $entry->id;
            if ($entry instanceof Invoice) {
                $entry = $lock ? Invoice::lockForUpdate()->findOrFail($entry->id) : $entry;
                if (! $entry->status->isApproved()) {
                    continue;
                }
                $pending = $pending->concat($this->getConflictingInvoices($entry, $processedInvoices));
                $pending = $pending->concat($entry->ancillaryCosts()->where('status', InvoiceStatus::APPROVED)
                    ->when($lock, fn ($query) => $query->lockForUpdate())->get());
                if (! $initialIds->has($entry->id)) {
                    $candidates = $candidates->concat($service->dependentTransfers($entry, $lock));
                }
            } else {
                $pending = $pending->concat($service->dependents($entry, $lock, $seen));
            }
            $entries->put($key, $entry);
        }

        $invoices = $entries->whereInstanceOf(Invoice::class);
        $transfers = $this->uncoveredTransfers($invoices, $candidates, $lock);

        return [$entries->values()->concat($transfers), $candidates->pluck('id')->unique()->values()->all()];
    }

    /** Replay later transfers against the balances left by reversing the invoice batch. */
    private function uncoveredTransfers(Collection $invoices, Collection $candidates, bool $lock): Collection
    {
        $uncovered = collect();
        foreach ($candidates->groupBy('product_id') as $productId => $group) {
            $product = Product::when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($productId);
            $warehouse = app(WarehouseService::class);
            $changes = $warehouse->reversalDeltas($product, [], $invoices);
            if (! array_filter($changes, fn ($delta) => $delta < 0)) {
                continue;
            }

            // Include downstream transfers, even when neither warehouse was on the original invoice.
            $transfers = WarehouseTransfer::where('product_id', $productId)->where('is_active', true)
                ->whereDate('transferred_at', '>=', $group->min('transferred_at')->toDateString())
                ->orderBy('transferred_at')->orderByRaw('COALESCE(reactivated_at, created_at, transferred_at)')->orderByRaw('COALESCE(posting_order, id)')
                ->when($lock, fn ($query) => $query->lockForUpdate())->get();
            $stocks = WarehouseProductStock::where('product_id', $productId)
                ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('quantity', 'warehouse_id');
            foreach ($warehouse->reversalDeltas($product, $transfers, []) as $id => $delta) {
                $stocks[$id] = round(($stocks[$id] ?? 0) + $delta, 2);
            }
            $affected = $group->pluck('id')->flip();
            $downstream = [];
            foreach ($transfers as $transfer) {
                $from = $transfer->from_warehouse_id;
                $to = $transfer->to_warehouse_id;
                $quantity = (float) $transfer->quantity;
                if (($affected->has($transfer->id) || isset($downstream[$from]))
                    && ($changes[$from] ?? 0) < 0 && round($stocks[$from] + $changes[$from], 2) < $quantity) {
                    $uncovered->push($transfer);
                    $changes[$from] += $quantity;
                    $changes[$to] = ($changes[$to] ?? 0) - $quantity;
                    $downstream[$to] = true;
                }
                $stocks[$from] = round($stocks[$from] - $quantity, 2);
                $stocks[$to] = round($stocks[$to] + $quantity, 2);
            }
        }

        return $uncovered;
    }

    /**
     * Find all conflicting invoices, their ancillary costs, and referenced products
     *
     * Returns an array with four elements:
     * - Invoice conflicts (excluding the original invoice)
     * - AncillaryCost conflicts (from conflicting invoices)
     * - Product conflicts (products referenced in conflicts)
     * - Active warehouse transfers
     */
    public function findAllConflictsRecursively(Invoice $invoice, bool $paginate = false, ?Collection $entries = null): array
    {
        $entries ??= $this->invoiceTransferConflicts($invoice);
        $transfers = $entries->whereInstanceOf(WarehouseTransfer::class)->sortBy([['transferred_at', 'desc'], ['id', 'desc']])->values();

        // Find all conflicting invoices recursively.
        $invoiceOnly = $transfers->isEmpty() && $entries->whereInstanceOf(AncillaryCost::class)->isEmpty();
        $conflictingInvoices = $invoiceOnly
            ? $this->findConflictingInvoices($invoice)
            : $entries->whereInstanceOf(Invoice::class)->all();

        // Exclude the original invoice from results
        $conflictingInvoices = array_filter($conflictingInvoices, fn ($inv) => $inv->id !== $invoice->id);

        // Find ancillary costs and products from conflicting invoices
        $conflictingAncillaryCosts = $invoiceOnly
            ? $this->findConflictingAncillaryCostsFromInvoices($conflictingInvoices)
            : $entries->whereInstanceOf(AncillaryCost::class)->all();
        $conflictingProducts = $this->findConflictingProductsFromInvoices($conflictingInvoices);

        if ($paginate) {
            $transferPage = $this->paginateConflictItems($transfers, 5);
            (new EloquentCollection($transferPage->getCollection()))->loadMissing(['product', 'fromWarehouse', 'toWarehouse']);

            return [
                $this->paginateConflictItems(collect($conflictingInvoices)->sortByDesc('date'), 5),
                $this->paginateConflictItems(collect($conflictingAncillaryCosts)->sortByDesc('date'), 5),
                $this->paginateConflictItems(collect($conflictingProducts), 5),
                $transferPage,
            ];
        }

        (new EloquentCollection($transfers))->loadMissing(['product', 'fromWarehouse', 'toWarehouse']);

        return [$conflictingInvoices, $conflictingAncillaryCosts, $conflictingProducts, $transfers];
    }

    /**
     * Get all invoices that need to be inactivated before the given invoice can be modified.
     * This method recursively follows the chain of invoice conflicts.
     *
     * For inactivation, we only care about invoice dependencies, not products or ancillary costs.
     */
    private function getConflictingInvoices(Invoice $invoice, array &$processedIds = []): array
    {
        $key = 'Invoice:'.$invoice->id;
        // Avoid infinite loops
        if (in_array($key, $processedIds)) {
            return [];
        }

        $processedIds[] = $key;
        $conflicts = [$invoice];

        // // Ensure the invoice is fully loaded
        // if (! isset($invoice->status)) {
        //     $invoice = Invoice::findOrFail($invoice->id);
        // }

        // Get product IDs from this invoice
        $productIds = $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')->toArray();

        if (empty($productIds)) {
            return $conflicts;
        }

        // Find subsequent approved invoices that reference the same products
        $subsequentInvoices = Invoice::query()->where('id', '!=', $invoice->id)
            ->where(function ($q) use ($invoice) {
                $q->where('date', '>', $invoice->date)
                    ->orWhere(function ($sub) use ($invoice) {
                        $sub->where('date', $invoice->date)
                            ->where('id', '>', $invoice->id);
                    });
            })
            ->where('status', InvoiceStatus::APPROVED)
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)
                ->whereIn('itemable_id', $productIds)
            )
            ->when(InvoiceService::subsequentBlockingTypes($invoice), fn ($q, $types) => $q->whereIn('invoice_type', $types))
            ->get();

        if ($invoice->invoice_type->isBeginningInventory()) {
            $subsequentInvoices = $subsequentInvoices->merge(Invoice::normalInventoryMovements()
                ->where('status', InvoiceStatus::APPROVED)->get())->unique('id');
        }

        // Recursively find conflicts for each subsequent invoice
        foreach ($subsequentInvoices as $subsequentInvoice) {
            $nestedConflicts = $this->getConflictingInvoices($subsequentInvoice, $processedIds);
            $conflicts = array_merge($conflicts, $nestedConflicts);
        }

        return $conflicts;
    }

    /**
     * Recursively find all invoices that conflict with the given invoice
     *
     * An invoice conflicts if it cannot change status (approve/unapprove) due to other invoices.
     * This method follows the chain of conflicts to find all dependent invoices.
     *
     * @deprecated Use getConflictingInvoices for inactivation operations
     */
    private function findConflictingInvoices(Invoice $invoice, array &$processedIds = []): array
    {
        $key = 'Invoice:'.$invoice->id;

        // Avoid infinite loops by tracking processed invoices
        if (in_array($key, $processedIds)) {
            return [];
        }

        $processedIds[] = $key;
        $conflicts = [$invoice];

        // Ensure the invoice has status loaded
        if (! isset($invoice->status)) {
            $invoice = Invoice::findOrFail($invoice->id);
        }

        // Get validation decision which contains conflicting invoices
        $decision = InvoiceService::getChangeStatusValidation($invoice);

        // Recursively find conflicts from each conflicting item
        foreach ($decision->conflictsItems as $conflictItem) {
            $conflictModel = $this->resolveConflictToModel($conflictItem);

            if ($conflictModel instanceof Invoice) {
                $nestedConflicts = $this->findConflictingInvoices($conflictModel, $processedIds);
                $conflicts = array_merge($conflicts, $nestedConflicts);
            }
        }

        return $conflicts;
    }

    /**
     * Find ancillary costs that belong to conflicting invoices and have conflicts themselves
     *
     * Ancillary costs are only conflicts if:
     * 1. They belong to a conflicting invoice
     * 2. They are approved
     * 3. They cannot change status (have their own validation issues)
     */
    private function findConflictingAncillaryCostsFromInvoices(array $invoices): array
    {
        $conflictingAncillaryCosts = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice->ancillaryCosts as $ancillaryCost) {
                // Only consider approved ancillary costs
                if (! $ancillaryCost->status->isApproved()) {
                    continue;
                }

                // Check if this ancillary cost has validation conflicts
                $validation = AncillaryCostService::getChangeStatusValidation($ancillaryCost);

                if (! $validation['allowed']) {
                    $conflictingAncillaryCosts[] = $ancillaryCost;
                }
            }
        }

        return $conflictingAncillaryCosts;
    }

    /**
     * Extract products referenced in validation conflicts from invoices
     *
     * Products appear in conflicts for inventory/stock validation issues
     */
    private function findConflictingProductsFromInvoices(array $invoices): array
    {
        $products = [];
        $productIds = [];

        foreach ($invoices as $invoice) {
            $decision = InvoiceService::getChangeStatusValidation($invoice);

            foreach ($decision->conflictsItems as $conflictItem) {
                $model = $this->resolveConflictToModel($conflictItem);

                if ($model instanceof Product && ! in_array($model->id, $productIds)) {
                    $products[] = $model;
                    $productIds[] = $model->id;
                }
            }
        }

        return $products;
    }

    /**
     * Resolve a conflict item (array or Model) to its actual Model instance
     */
    private function resolveConflictToModel(array|Model $conflict): ?Model
    {
        if ($conflict instanceof Model) {
            return $this->ensureModelLoaded($conflict);
        }

        return $this->resolveConflictArrayToModel($conflict);
    }

    /**
     * Convert conflict array structure to Model instance
     */
    private function resolveConflictArrayToModel(array $conflict): ?Model
    {
        $type = $conflict['type'] ?? null;
        $id = $conflict['id'] ?? null;

        if (! $type || ! $id) {
            return null;
        }

        $modelClass = match (true) {
            in_array($type, InvoiceType::cases(), true) => Invoice::class,
            $type === 'ancillarycost' => AncillaryCost::class,
            default => Product::class,
        };

        return $modelClass::findOrFail($id);
    }

    /**
     * Ensure model is fully loaded from database (not just a reference)
     */
    private function ensureModelLoaded(Model $model): Model
    {
        return $model->exists ? $model::findOrFail($model->id) : $model;
    }

    /**
     * Paginate a collection of conflict items for display
     */
    private function paginateConflictItems(Collection $conflictItems, int $perPage): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $conflictItems->forPage($page, $perPage),
            $conflictItems->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }
}
