<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupActionService
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AncillaryCostService $ancillaryCostService,
        private readonly PaymentService $paymentService
    ) {}

    public function approveInactiveInvoices(): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        DB::transaction(function () {
            InvoiceService::lockExternalReferenceScope((int) getActiveFiscalYear());

            // Match status validation and inventory costing: date, then internal ID.
            $invoices = Invoice::where(function ($query) {
                $query->where('status', InvoiceStatus::APPROVED_INACTIVE)
                    ->orWhereHas('ancillaryCosts', fn ($costs) => $costs->where('status', InvoiceStatus::APPROVED_INACTIVE));
            })->with(['items', 'moadianHistories' => fn ($histories) => $histories->lockForUpdate()])
                ->orderBy('date')->orderBy('id')->lockForUpdate()->get();

            $retainedMovements = $this->retainedMovementsToReplay($invoices);

            // Put only the affected quantities back on their historical timeline.
            // They are reapplied at each retained invoice's turn in this transaction.
            foreach ($invoices->reverse() as $invoice) {
                if (isset($retainedMovements[$invoice->id])) {
                    ProductService::subProductsQuantities($retainedMovements[$invoice->id]['items'], $invoice->invoice_type);
                }
            }

            foreach ($invoices as $invoice) {
                if ($invoice->status === InvoiceStatus::APPROVED_INACTIVE) {
                    $decision = $this->invoiceService->getChangeStatusDecision($invoice, 'approved');

                    if ($decision->hasErrors()) {

                        $conflicts = $decision->toText();

                        throw ValidationException::withMessages([
                            'invoice' => [__('Invoice #:number cannot be approved because it has conflicts with: :conflicts', ['number' => $invoice->number, 'conflicts' => $conflicts])],
                        ]);
                    }

                    $this->invoiceService->changeInvoiceStatus($invoice, 'approved', replayingRetainedMovements: true);

                    if (isset($retainedMovements[$invoice->id])) {
                        $movement = $retainedMovements[$invoice->id];
                        ProductService::addProductsQuantities($movement['items'], $invoice->invoice_type);
                        CostOfGoodsService::updateProductsAverageCost($invoice, array_column($movement['items'], 'itemable_id'));
                        ProductService::updateWarehouseAverageCosts($invoice, $movement['warehouseProductIds']);
                    }
                }

                // Restore costs before payments: a fully paid purchase may also
                // include ancillary costs in its payable amount.
                foreach ($invoice->ancillaryCosts()->where('status', InvoiceStatus::APPROVED_INACTIVE)->get() as $ancillaryCost) {
                    $validation = $this->ancillaryCostService->getChangeStatusValidation($ancillaryCost);

                    if (! $validation['allowed']) {
                        $reason = $validation['reason'] ?? __('unknown reason');
                        throw ValidationException::withMessages([
                            'ancillary_cost' => [__('Invoice #:invoice_number: Ancillary Cost #:id cannot be approved due to: :reason', ['invoice_number' => $invoice->number, 'id' => $ancillaryCost->id, 'reason' => $reason])],
                        ]);
                    }

                    $this->ancillaryCostService->changeAncillaryCostStatus($ancillaryCost, 'approve');
                }

                foreach ($invoice->payments()->whereNull('document_id')->whereNull('cheque_id')->get() as $payment) {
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

                $this->paymentService->syncInvoiceStatus($invoice->fresh());
            }
        });
    }

    /**
     * Retained movements for products whose stock baseline is rebuilt by an opening.
     * Warehouse cost replay starts once an earlier restoration affects that warehouse.
     *
     * @return array<int, array{items: array, warehouseProductIds: array}>
     */
    private function retainedMovementsToReplay(EloquentCollection $invoices): array
    {
        $openingProducts = [];
        $restoredWarehouseProducts = [];
        $movements = [];

        foreach ($invoices as $invoice) {
            if (! $invoice->status->isApprovedInactive()) {
                continue;
            }

            $productItems = $invoice->items->where('itemable_type', Product::class);
            if ($invoice->document_id === null || ! $invoice->isSentToMoadian()) {
                foreach ($productItems as $item) {
                    if ($invoice->invoice_type->isBeginningInventory()) {
                        $openingProducts[$item->itemable_id] = true;
                    }

                    $restoredWarehouseProducts[$invoice->warehouse_id][$item->itemable_id] = true;
                }

                continue;
            }

            $items = $productItems->filter(fn (InvoiceItem $item) => isset($openingProducts[$item->itemable_id]));
            if ($items->isNotEmpty()) {
                $movements[$invoice->id] = [
                    'items' => $items->values()->toArray(),
                    'warehouseProductIds' => $items->filter(fn (InvoiceItem $item) => isset($restoredWarehouseProducts[$invoice->warehouse_id][$item->itemable_id]))
                        ->pluck('itemable_id')->all(),
                ];
            }
        }

        return $movements;
    }

    /** Conflicts are resolvable only when every conflicting product allows overselling. */
    public function canResolveConflicts(Invoice $invoice): bool
    {
        return $this->conflictResolutionSummary($invoice)['allowedToResolve'];
    }

    /** Whether any dependent invoice was sent to Moadian and will be inactivated by status only. */
    public function hasSentConflictingInvoices(Invoice $invoice): bool
    {
        return $this->conflictResolutionSummary($invoice)['sentConflictsExist'];
    }

    /**
     * Resolvability and sent-invoice flags from a single conflict walk.
     *
     * @return array{allowedToResolve: bool, sentConflictsExist: bool}
     */
    public function conflictResolutionSummary(Invoice $invoice): array
    {
        [$invoices, , $products] = $this->findAllConflictsRecursively($invoice);

        return [
            'allowedToResolve' => collect($products)->every(fn ($product) => (bool) $product->oversell),
            'sentConflictsExist' => EloquentCollection::make($invoices)->loadMissing('moadianHistories')
                ->contains(fn (Invoice $conflict) => $conflict->isSentToMoadian()),
        ];
    }

    public function inactivateDependentInvoices(Invoice $invoice): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        DB::transaction(function () use ($invoice) {
            InvoiceService::lockExternalReferenceScope((int) $invoice->fiscal_year_id);
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id)->loadLockedMoadianHistories();

            if ($invoice->isSentToMoadian()) {
                throw ValidationException::withMessages([
                    'invoice' => [__('This invoice was sent to Moadian, so conflicts cannot be resolved for it.')],
                ]);
            }

            // Reverse the approval order so later inventory movements are undone first.
            $conflictIds = collect($this->getConflictingInvoices($invoice))->pluck('id');
            $sortedInvoices = Invoice::whereKey($conflictIds->all())
                ->whereIn('status', InvoiceStatus::approvedOrSettled())
                ->with(['moadianHistories' => fn ($histories) => $histories->lockForUpdate()])
                ->orderByDesc('date')->orderByDesc('id')->lockForUpdate()->get();

            foreach ($sortedInvoices as $conflictInvoice) {
                if ($conflictInvoice->isSentToMoadian()) {
                    $this->invoiceService->changeInvoiceStatus($conflictInvoice, 'approved_inactive');

                    continue;
                }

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
                $this->invoiceService->changeInvoiceStatus($conflictInvoice, 'unapproved');
                $conflictInvoice->status = InvoiceStatus::APPROVED_INACTIVE;
                $conflictInvoice->save();
            }
        });
    }

    /**
     * Find all conflicting invoices, their ancillary costs, and referenced products
     *
     * Returns an array with three elements:
     * - Invoice conflicts (excluding the original invoice)
     * - AncillaryCost conflicts (from conflicting invoices)
     * - Product conflicts (products referenced in conflicts)
     */
    public function findAllConflictsRecursively(Invoice $invoice, bool $paginate = false): array
    {
        // Find all conflicting invoices recursively
        $conflictingInvoices = $this->findConflictingInvoices($invoice);

        // Exclude the original invoice from results
        $conflictingInvoices = array_filter($conflictingInvoices, fn ($inv) => $inv->id !== $invoice->id);

        // Find ancillary costs and products from conflicting invoices
        $conflictingAncillaryCosts = $this->findConflictingAncillaryCostsFromInvoices($conflictingInvoices);
        $conflictingProducts = $this->findConflictingProductsFromInvoices($conflictingInvoices);

        if ($paginate) {
            return [
                $this->paginateConflictItems(collect($conflictingInvoices)->sortByDesc('date'), 5),
                $this->paginateConflictItems(collect($conflictingAncillaryCosts)->sortByDesc('date'), 5),
                $this->paginateConflictItems(collect($conflictingProducts), 5),
            ];
        }

        return [$conflictingInvoices, $conflictingAncillaryCosts, $conflictingProducts];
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
        $subsequentInvoices = Invoice::where('id', '!=', $invoice->id)
            ->where(function ($q) use ($invoice) {
                $q->where('date', '>', $invoice->date)
                    ->orWhere(function ($sub) use ($invoice) {
                        $sub->where('date', $invoice->date)
                            ->where('id', '>', $invoice->id);
                    });
            })
            ->whereIn('status', InvoiceStatus::approvedOrSettled())
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)
                ->whereIn('itemable_id', $productIds)
            )
            ->get();

        if ($invoice->invoice_type->isBeginningInventory()) {
            $subsequentInvoices = $subsequentInvoices->merge(Invoice::normalInventoryMovements()
                ->whereIn('status', InvoiceStatus::approvedOrSettled())->get())->unique('id');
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
