<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Models\AncillaryCost;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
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

        // Match status validation and inventory costing: date, then internal ID.
        $invoices = Invoice::where(function ($query) {
            $query->where('status', InvoiceStatus::APPROVED_INACTIVE)
                ->orWhereHas('ancillaryCosts', fn ($costs) => $costs->where('status', InvoiceStatus::APPROVED_INACTIVE));
        })->orderBy('date')->orderBy('id')->get();

        DB::transaction(function () use ($invoices) {
            foreach ($invoices as $invoice) {
                if ($invoice->status === InvoiceStatus::APPROVED_INACTIVE) {
                    $decision = $this->invoiceService->getChangeStatusDecision($invoice, 'approved');

                    if ($decision->hasErrors()) {

                        $conflicts = $decision->toText();

                        throw ValidationException::withMessages([
                            'invoice' => [__('Invoice #:number cannot be approved because it has conflicts with: :conflicts', ['number' => $invoice->number, 'conflicts' => $conflicts])],
                        ]);
                    }

                    $this->invoiceService->changeInvoiceStatus($invoice, 'approved');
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
        });
    }

    /**
     * Dependent invoices whose Moadian submissions will remain after deactivation in Amir.
     */
    public function sentDependentInvoices(Invoice $invoice): Collection
    {
        return collect($this->getConflictingInvoices($invoice))->unique('id')
            ->filter(fn ($conflict) => $conflict->isNot($invoice) && $conflict->status->isApproved() && $conflict->isSentToMoadian())
            ->values();
    }

    /** Return false when payment reversal needs confirmation before any invoice is changed. */
    public function inactivateDependentInvoices(Invoice $invoice, bool $confirmPaymentReversal = false): bool
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($invoice);

        // Find all conflicting invoices recursively (only invoices, not products or ancillary costs)
        $conflictingInvoices = $this->getConflictingInvoices($invoice);

        // Reverse the approval order so later inventory movements are undone first.
        $sortedInvoices = collect($conflictingInvoices)->unique('id')
            ->filter(fn ($conflict) => $conflict->status->isApproved())->sortBy([
                ['date', 'desc'],
                ['id', 'desc'],
            ])->values()->all();

        return DB::transaction(function () use ($invoice, $sortedInvoices, $confirmPaymentReversal) {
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

            // Payment approval takes the invoice lock, so the warning covers every payment this action can reverse.
            if (! $confirmPaymentReversal && Payment::whereIn('invoice_id', $lockedInvoices->pluck('id'))
                ->where('status', PaymentStatus::APPROVED)->whereNull('cheque_id')->whereNotNull('document_id')
                ->lockForUpdate()->first(['id'])) {
                return false;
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

                foreach ($conflictInvoice->payments()->where('status', PaymentStatus::APPROVED)
                    ->whereNull('cheque_id')->whereNotNull('document_id')->get() as $payment) {
                    $this->paymentService->unapprovePayment($payment, becauseInvoiceWasUnapproved: true);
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

            return true;
        }, 5);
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
            ->where('status', InvoiceStatus::APPROVED)
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)
                ->whereIn('itemable_id', $productIds)
            )
            // Match InvoiceService status rules: a SELL depends only on later cost-changing invoices.
            // Later sales after one of those are still found through it recursively.
            ->when($invoice->invoice_type === InvoiceType::SELL, fn ($q) => $q->whereIn('invoice_type', InvoiceService::averageCostChangingTypes()))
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
