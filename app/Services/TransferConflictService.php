<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\WarehouseTransfer;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferConflictService
{
    public const PREVIEW_PER_PAGE = 5;

    public function direct(WarehouseTransfer $transfer, bool $lock = false, array $seen = []): Collection
    {
        [$transfers, $invoices] = $this->directQueries($transfer, $seen);

        return $transfers->when($lock, fn ($q) => $q->lockForUpdate())->get()->toBase()
            ->concat($invoices->when($lock, fn ($q) => $q->lockForUpdate())->get());
    }

    /** Check all visible active transfers with one query, using the same predicates as direct(). */
    public function conflictingIds(Collection $transfers): Collection
    {
        $query = null;
        foreach ($transfers->where('is_active', true) as $transfer) {
            $candidate = DB::query()->selectRaw('? as transfer_id', [$transfer->id]);
            foreach ($this->directQueries($transfer) as $dependency) {
                $candidate->orWhereExists($dependency->toBase());
            }
            $query = $query ? $query->unionAll($candidate) : $candidate;
        }

        return $query ? $query->pluck('transfer_id') : collect();
    }

    private function directQueries(WarehouseTransfer $transfer, array $seen = []): array
    {
        $at = WarehouseService::postedAt($transfer);
        $date = $transfer->transferred_at->toDateString();
        $ids = [$transfer->from_warehouse_id, $transfer->to_warehouse_id];
        $warehouse = fn ($q) => $q->whereIn('warehouse_id', $ids)->orWhereNull('warehouse_id');
        // Legacy transfers can lack a cutoff. Include same-second documents
        // when their relative posting order cannot be established.
        $later = fn ($q) => $q->where('created_at', '>', $at)
            ->orWhere(fn ($same) => $same->where('created_at', $at)
                ->when($transfer->last_document_id !== null, fn ($q) => $q->where('id', '>', $transfer->last_document_id)));

        $transfers = WarehouseTransfer::where('is_active', true)->whereKeyNot($transfer->id)->where('product_id', $transfer->product_id)
            ->when($seen[WarehouseTransfer::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->where(fn ($q) => $q->whereIn('from_warehouse_id', $ids)->orWhereIn('to_warehouse_id', $ids))
            ->where(fn ($q) => $q->whereDate('transferred_at', '>', $date)
                ->orWhere(fn ($same) => $same->whereDate('transferred_at', $date)
                    ->where(WarehouseService::postedAfter($at, fn ($order) => $order->whereRaw('COALESCE(posting_order, id) > ?', [$transfer->posting_order ?? $transfer->id])))));

        $invoices = Invoice::with(['items', 'document'])->where('status', InvoiceStatus::APPROVED)->where($warehouse)
            ->when($seen[Invoice::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)->where('itemable_id', $transfer->product_id))
            ->where(fn ($q) => $q->whereDate('date', '>', $date)
                ->orWhere(fn ($same) => $same->whereDate('date', $date)
                    ->where(fn ($posting) => $posting->whereHas('document', $later)
                        ->orWhereHas('inventoryAdjustments', fn ($line) => $line
                            ->where('approved_at', $transfer->last_document_id === null ? '>=' : '>', $at)))));

        return [$transfers, $invoices];
    }

    public function dependents(Invoice|AncillaryCost $entry, bool $lock, array $seen = []): Collection
    {
        $result = collect();
        foreach ($this->dependentsQueries($entry, $seen) as $query) {
            $result = $result->concat($query->when($lock, fn ($q) => $q->lockForUpdate())->get());
        }

        return $result;
    }

    private function dependentsQueries(Invoice|AncillaryCost $entry, array $seen = []): array
    {
        $invoice = $entry instanceof Invoice ? $entry : $entry->invoice;
        $products = $entry instanceof Invoice
            ? $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')
            : $entry->items->pluck('product_id');
        $at = $entry->document?->created_at ?? $entry->created_at;
        $adjustment = $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT;

        $invoices = Invoice::with(['items', 'document'])->where('status', InvoiceStatus::APPROVED)->whereKeyNot($invoice->id)
            ->when($seen[Invoice::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)->whereIn('itemable_id', $products))
            ->where(function ($q) use ($invoice, $adjustment, $at) {
                $q->where('date', '>', $invoice->date)
                    ->orWhere(fn ($same) => $same->where('date', $invoice->date)->where('id', '>', $invoice->id));
                if ($adjustment) {
                    $q->orWhereHas('document', fn ($doc) => $doc->where('created_at', '>', $at)
                        ->orWhere(fn ($same) => $same->where('created_at', $at)
                            ->when($invoice->document_id !== null, fn ($q) => $q->where('id', '>', $invoice->document_id))));
                }
            });

        $costs = AncillaryCost::with(['invoice', 'items', 'document'])->where('status', InvoiceStatus::APPROVED)
            ->when($seen[AncillaryCost::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids));
        if ($entry instanceof AncillaryCost) {
            $costs->where('date', '>', $entry->date)->whereHas('items', fn ($q) => $q->whereIn('product_id', $products));

            return [$invoices, $costs];
        }

        $costs->where(function ($q) use ($invoice, $adjustment, $products, $at) {
            $q->where('invoice_id', $invoice->id);
            if ($adjustment) {
                $q->orWhere(fn ($cost) => $cost->whereHas('items', fn ($i) => $i->whereIn('product_id', $products))
                    ->whereHas('document', fn ($doc) => $doc->where('created_at', '>', $at)
                        ->orWhere(fn ($same) => $same->where('created_at', $at)
                            ->when($invoice->document_id !== null, fn ($q) => $q->where('id', '>', $invoice->document_id)))));
            }
        });

        return [$invoices, $costs, $this->dependentTransfersQuery($invoice, $seen)];
    }

    public function dependentTransfers(Invoice $invoice, bool $lock = false, array $seen = []): Collection
    {
        return $this->dependentTransfersQuery($invoice, $seen)
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    private function dependentTransfersQuery(Invoice $invoice, array $seen = [])
    {
        $products = $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id');
        $adjustment = $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT;
        $at = $invoice->document?->created_at ?? $invoice->created_at;

        return WarehouseTransfer::where('is_active', true)->whereIn('product_id', $products)
            ->when($seen[WarehouseTransfer::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->when(! $adjustment && $invoice->warehouse_id, fn ($q) => $q->where(fn ($w) => $w
                ->where('from_warehouse_id', $invoice->warehouse_id)->orWhere('to_warehouse_id', $invoice->warehouse_id)))
            ->where(function ($q) use ($invoice, $adjustment, $at) {
                $postedAfter = WarehouseService::postedAfterDocument($at, $invoice->document_id ?? 0);
                $date = $invoice->date->toDateString();
                $q->whereDate('transferred_at', '>', $date)
                    ->orWhere(fn ($same) => $same->whereDate('transferred_at', $date)->where($postedAfter));
                // Adjustments also enforce the actual posting order when reversed.
                if ($adjustment) {
                    $q->orWhere($postedAfter);
                }
            });
    }

    private function dependencyQueries(WarehouseTransfer|Invoice|AncillaryCost $entry, array $seen = []): array
    {
        return $entry instanceof WarehouseTransfer
            ? $this->directQueries($entry, $seen)
            : $this->dependentsQueries($entry, $seen);
    }

    /** Postorder puts dependencies before their parent, even across product and warehouse boundaries. */
    public function ordered(WarehouseTransfer $root, bool $lock = false): Collection
    {
        $rootKey = $root::class.':'.$root->id;
        $nodes = [$rootKey => $root];
        $known = [$root::class => [$root->id => true]];
        $seen = [];
        $seenByClass = [];
        $ordered = collect();
        $stack = [[$rootKey, null]];

        while ($stack !== []) {
            $top = array_key_last($stack);
            [$key, $children] = $stack[$top];

            if ($children === null) {
                if (isset($seen[$key])) {
                    array_pop($stack);

                    continue;
                }
                $seen[$key] = true;
                $entry = $nodes[$key];
                $seenByClass[$entry::class][$entry->id] = true;
                $seenIds = array_map('array_keys', $seenByClass);
                $childKeys = [];
                foreach ($this->dependencyQueries($entry, $seenIds) as $query) {
                    $model = $query->getModel();
                    $class = $model::class;
                    $pendingIds = array_keys(array_diff_key($known[$class] ?? [], $seenByClass[$class] ?? []));
                    if ($pendingIds !== []) {
                        $existingIds = (clone $query)
                            ->setEagerLoads([])
                            ->whereKey($pendingIds)
                            ->toBase()
                            ->pluck($model->getQualifiedKeyName());
                        foreach ($existingIds as $existingId) {
                            $childKeys[] = $class.':'.$existingId;
                        }
                        $query->whereKeyNot($pendingIds);
                    }
                    foreach ($query->when($lock, fn ($q) => $q->lockForUpdate())->get() as $child) {
                        $childKey = $child::class.':'.$child->id;
                        $nodes[$childKey] = $child;
                        $known[$child::class][$child->id] = true;
                        $childKeys[] = $childKey;
                    }
                }
                $stack[$top][1] = array_reverse($childKeys);
            }

            if ($stack[$top][1] !== []) {
                $nextKey = array_pop($stack[$top][1]);
                if (! isset($seen[$nextKey])) {
                    $stack[] = [$nextKey, null];
                }

                continue;
            }

            array_pop($stack);
            $ordered->push($nodes[$key]);
        }

        $ordered->pop();

        return $ordered;
    }

    public function snapshot(WarehouseTransfer $root, Collection $entries): string
    {
        // Include persisted values because two edits can share the same updated_at second.
        $versions = $entries->mapWithKeys(fn ($entry) => [$entry::class.':'.$entry->id => [
            $entry->getRawOriginal(),
            $entry instanceof Invoice && $entry->isSentToMoadian(),
        ]])->sortKeys();

        return hash_hmac('sha256', json_encode([$root->getRawOriginal(), $versions], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function paginate(Collection $entries, int $perPage = self::PREVIEW_PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        $page ??= Paginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $entries->forPage($page, $perPage)->values(),
            $entries->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }

    public function resolve(WarehouseTransfer $root, WarehouseService $warehouse, string $snapshot): void
    {
        FiscalYearOperationLockService::transaction((int) $root->fiscal_year_id, function () use ($root, $warehouse, $snapshot) {
            $root = WarehouseTransfer::where('is_active', true)->lockForUpdate()->findOrFail($root->id);
            $entries = $this->ordered($root, lock: true);
            $invoices = new EloquentCollection($entries->whereInstanceOf(Invoice::class));
            $invoices->load(['moadianHistories' => fn ($query) => $query->lockForUpdate()]);

            if (! hash_equals($this->snapshot($root, $entries), $snapshot)) {
                throw ValidationException::withMessages([
                    'snapshot' => __('Transfer conflicts have changed. Review the list and confirm again.'),
                ])->redirectTo(route('warehouses.transfer-conflicts', $root));
            }

            $year = FiscalYear::findOrFail($root->fiscal_year_id);
            $this->inactivateEntries($entries->push($root), $warehouse, $year, $root);
        }, externalReference: true, attempts: 5);
    }

    /** Inactivate a complete invoice/transfer dependency batch in the caller's transaction. */
    public function inactivateEntries(Collection $entries, WarehouseService $warehouse, FiscalYear $year, ?WarehouseTransfer $root = null, array $reviewedTransferIds = []): void
    {
        $transfers = $entries->whereInstanceOf(WarehouseTransfer::class)->values();
        $costs = $entries->whereInstanceOf(AncillaryCost::class)->values();
        $invoices = $entries->whereInstanceOf(Invoice::class)->values();

        if ($root === null && $transfers->isNotEmpty()) {
            abort_unless(auth()->user()?->canAny(['warehouses.transfer-activate', 'warehouses.*']), 403);
        }
        if ($costs->isNotEmpty() || $invoices->isNotEmpty()) {
            abort_unless(auth()->user()->canAny(['invoices.group-action', 'invoices.*']), 403);
        }
        if ($invoices->contains('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)) {
            InventoryAdjustmentService::authorizeStatusChange(InvoiceStatus::UNAPPROVED);
        }

        (new EloquentCollection($costs))->loadMissing('items');
        (new EloquentCollection($invoices))->loadMissing('inventoryAdjustments');

        $batchCostIds = $costs->pluck('id')->all();
        $batchInvoiceIds = $invoices->pluck('id')->all();
        $affectedProductIds = $transfers->pluck('product_id')
            ->concat($costs->flatMap(fn (AncillaryCost $cost) => $cost->items->pluck('product_id')))
            ->concat($invoices->flatMap(fn (Invoice $invoice) => $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')))
            ->concat($invoices->flatMap(fn (Invoice $invoice) => $invoice->inventoryAdjustments->pluck('product_id')))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        // Hide the reviewed batch from standalone dependency checks inside this transaction.
        // The original models retain their posting data for validation and document reversal. Any failure rolls all of these changes back.
        foreach ($transfers as $transfer) {
            $transfer->update(['is_active' => false]);
        }
        Invoice::whereKey($batchInvoiceIds)->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        AncillaryCost::whereKey($batchCostIds)->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        InventoryAdjustment::whereIn('invoice_id', $batchInvoiceIds)->update(['approved_at' => null]);

        foreach ($invoices as $invoice) {
            $this->validateInvoiceReversal($invoice, $batchInvoiceIds, $reviewedTransferIds);
        }

        $adjustments = new EloquentCollection($invoices->where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->values());
        if ($adjustments->isNotEmpty()) {
            $this->validateAdjustments($adjustments, $year);
        }

        $sortedCosts = $costs->sortByDesc(fn (AncillaryCost $cost) => [$cost->date->toDateString(), $cost->id]);
        foreach ($sortedCosts as $cost) {
            $validation = AncillaryCostService::getChangeStatusValidation($cost);
            if (! $validation['allowed']) {
                throw ValidationException::withMessages(['ancillary_cost' => $validation['reason']]);
            }
            // The status service reloads the locked row before reversing its posting.
            AncillaryCost::whereKey($cost->id)->update(['status' => InvoiceStatus::APPROVED]);
            app(AncillaryCostService::class)->changeAncillaryCostStatus($cost, 'unapprove');
            $cost->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        }

        // Rebuild while loss snapshots are available. All batch records are already inactive.
        $removedTransfers = $transfers->groupBy('product_id');
        foreach ($affectedProductIds as $productId) {
            $removedInvoices = $invoices->filter(fn (Invoice $invoice) => $invoice->items
                ->where('itemable_type', Product::class)
                ->contains('itemable_id', $productId)
                || $invoice->inventoryAdjustments->contains('product_id', $productId));
            $warehouse->recalculateAfterTransferRemoval(
                Product::findOrFail($productId),
                $removedTransfers->get($productId, []),
                $removedInvoices,
            );
        }

        foreach ($invoices->sortByDesc(fn (Invoice $invoice) => [$invoice->date->toDateString(), $invoice->id]) as $invoice) {
            $this->removeInvoicePosting($invoice);
        }

        // Confirm no direct conflict remains outside the batch, then remove the root transfer.
        if ($root && $this->direct($root)->isNotEmpty()) {
            throw ValidationException::withMessages(['quantity' => __('This transfer cannot be deleted after subsequent stock movements in either warehouse.')]);
        }
        $root?->delete();
    }

    private function validateInvoiceReversal(Invoice $invoice, array $batchInvoiceIds, array $reviewedTransferIds): void
    {
        $productIds = $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')->all();
        $original = $invoice->invoice_type->isVoid() && in_array($invoice->returned_invoice_id, $batchInvoiceIds, true)
            ? Invoice::find($invoice->returned_invoice_id)
            : null;
        // A void's original sale is still posted until this batch removes its
        // document. Preserve that relationship for the existing status validator.
        $original?->update(['status' => InvoiceStatus::APPROVED]);
        try {
            $decision = InvoiceService::decideInvoiceStatusChange(
                $invoice, $productIds, InvoiceStatus::UNAPPROVED, $batchInvoiceIds, $reviewedTransferIds,
            );
        } finally {
            $original?->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        }
        if ($decision->hasErrors()) {
            throw ValidationException::withMessages(['invoice' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
        }

        if (! $invoice->invoice_type->isVoid() && $invoice->external_reference_id !== null
            && InvoiceService::findActiveInvoiceByExternalReference($invoice->fiscal_year_id, $invoice->external_reference_id, $invoice->id, lockForUpdate: true)) {
            throw ValidationException::withMessages(['external_reference_id' => __('An invoice with this external reference ID already exists in the selected fiscal year.')]);
        }
    }

    private function validateAdjustments(EloquentCollection $adjustments, FiscalYear $year): void
    {
        $previews = new EloquentCollection($adjustments->map(fn (Invoice $invoice) => clone $invoice));
        app(InventoryAdjustmentService::class)->evaluateActions($previews, $year);
        foreach ($previews as $preview) {
            $decision = $preview->changeStatusValidation;
            if ($decision->hasErrors()) {
                throw ValidationException::withMessages(['status' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
            }
        }
    }

    private function removeInvoicePosting(Invoice $invoice): void
    {
        $document = $invoice->document;
        $invoice->forceFill(['status' => InvoiceStatus::APPROVED_INACTIVE, 'document_id' => null]);
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            $invoice->approver_id = null;
            foreach ($invoice->inventoryAdjustments as $line) {
                $line->forceFill([
                    'unit_cost' => $line->manual_unit_cost === false ? null : $line->unit_cost,
                    'approved_at' => null,
                    'approver_id' => null,
                    'product_cost_before' => null,
                ])->save();
            }
            if ($document) {
                DocumentService::deleteInventoryAdjustmentPosting($invoice->inventoryAdjustments->firstOrFail(), $document);
            }
        } elseif ($document) {
            DocumentService::deleteDocument($document->id);
        }
        $invoice->save();
    }
}
