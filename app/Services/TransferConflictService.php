<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\FiscalYear;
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
        [$transfers, $invoices, $costs] = $this->directQueries($transfer, $seen);

        return $transfers->when($lock, fn ($q) => $q->lockForUpdate())->get()->toBase()
            ->concat($invoices->when($lock, fn ($q) => $q->lockForUpdate())->get())
            ->concat($costs->when($lock, fn ($q) => $q->lockForUpdate())->get());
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
        $ids = [$transfer->from_warehouse_id, $transfer->to_warehouse_id];
        $warehouse = fn ($q) => $q->whereIn('warehouse_id', $ids)->orWhereNull('warehouse_id');
        // Legacy transfers can lack a cutoff. Include same-second documents
        // when their relative posting order cannot be established.
        $later = fn ($q, $column) => $q->where($column, '>', $at)
            ->orWhere(fn ($same) => $same->where($column, $at)
                ->when($transfer->last_document_id !== null, fn ($q) => $q->where('id', '>', $transfer->last_document_id)));

        $transfers = WarehouseTransfer::where('is_active', true)->where('product_id', $transfer->product_id)
            ->when($seen[WarehouseTransfer::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->where(fn ($q) => $q->whereIn('from_warehouse_id', $ids)->orWhereIn('to_warehouse_id', $ids))
            ->where(WarehouseService::postedAfter($at, fn ($same) => $same->whereRaw('COALESCE(posting_order, id) > ?', [$transfer->posting_order ?? $transfer->id])));

        $invoices = Invoice::with(['items', 'document'])->where('status', InvoiceStatus::APPROVED)->where($warehouse)
            ->when($seen[Invoice::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->whereHas('items', fn ($q) => $q->where('itemable_type', Product::class)->where('itemable_id', $transfer->product_id))
            ->where(fn ($q) => $q->whereHas('document', fn ($doc) => $later($doc, 'created_at'))
                ->orWhereHas('inventoryAdjustments', fn ($line) => $line
                    ->where('approved_at', $transfer->last_document_id === null ? '>=' : '>', $at)));

        $costs = AncillaryCost::with(['invoice', 'items', 'document'])->where('status', InvoiceStatus::APPROVED)
            ->when($seen[AncillaryCost::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->whereHas('items', fn ($q) => $q->where('product_id', $transfer->product_id))
            ->whereHas('invoice', $warehouse)
            ->whereHas('document', fn ($doc) => $later($doc, 'updated_at'));

        return [$transfers, $invoices, $costs];
    }

    private function dependents(Invoice|AncillaryCost $entry, bool $lock, array $seen = []): Collection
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
                        ->orWhere(fn ($same) => $same->where('created_at', $at)->where('id', '>', $invoice->document_id)));
                }
            })->when(InvoiceService::subsequentBlockingTypes($invoice), fn ($q, $types) => $q->whereIn('invoice_type', $types))
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();

        $costs = AncillaryCost::with(['invoice', 'items', 'document'])->where('status', InvoiceStatus::APPROVED)
            ->when($seen[AncillaryCost::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids));
        if ($entry instanceof AncillaryCost) {
            $costs->where('date', '>', $entry->date)->whereHas('items', fn ($q) => $q->whereIn('product_id', $products));
        } else {
            $costs->where(function ($q) use ($invoice, $adjustment, $products, $at) {
                $q->where('invoice_id', $invoice->id);
                if ($adjustment) {
                    $q->orWhere(fn ($cost) => $cost->whereHas('items', fn ($i) => $i->whereIn('product_id', $products))
                        ->whereHas('document', fn ($doc) => $doc->where('updated_at', '>', $at)
                            ->orWhere(fn ($same) => $same->where('updated_at', $at)->where('id', '>', $invoice->document_id))));
                }
            });
        }

        $result = $invoices->toBase()->concat($costs->when($lock, fn ($q) => $q->lockForUpdate())->get());
        if ($entry instanceof AncillaryCost) {
            return $result;
        }

        return $result->concat(WarehouseTransfer::where('is_active', true)->whereIn('product_id', $products)
            ->when($seen[WarehouseTransfer::class] ?? [], fn ($q, $ids) => $q->whereNotIn('id', $ids))
            ->when(! $adjustment && $invoice->warehouse_id, fn ($q) => $q->where(fn ($w) => $w
                ->where('from_warehouse_id', $invoice->warehouse_id)->orWhere('to_warehouse_id', $invoice->warehouse_id)))
            ->where(WarehouseService::postedAfterDocument($at, $invoice->document_id ?? 0))
            ->when($lock, fn ($q) => $q->lockForUpdate())->get());
    }

    /** Postorder puts dependencies before their parent, even across product and warehouse boundaries. */
    public function ordered(WarehouseTransfer $root, bool $lock = false): Collection
    {
        $seen = [];
        $seenIds = [];
        $ordered = collect();
        $visit = function ($entry) use (&$visit, &$seen, &$seenIds, $ordered, $lock) {
            $key = $entry::class.':'.$entry->id;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $seenIds[$entry::class][] = $entry->id;
            $children = $entry instanceof WarehouseTransfer
                ? $this->direct($entry, $lock, $seenIds)
                : $this->dependents($entry, $lock, $seenIds);
            foreach ($children as $child) {
                $visit($child);
            }
            $ordered->push($entry);
        };
        $visit($root);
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
        DB::transaction(function () use ($root, $warehouse, $snapshot) {
            $year = FiscalYear::lockForUpdate()->findOrFail($root->fiscal_year_id);
            app(FiscalYearMutationGuard::class)->ensureOpen($year);
            $root = WarehouseTransfer::where('is_active', true)->lockForUpdate()->findOrFail($root->id);
            $entries = $this->ordered($root, lock: true);
            $invoices = new EloquentCollection($entries->whereInstanceOf(Invoice::class));
            $invoices->load(['moadianHistories' => fn ($query) => $query->lockForUpdate()]);

            if (! hash_equals($this->snapshot($root, $entries), $snapshot)) {
                throw ValidationException::withMessages([
                    'snapshot' => __('Transfer conflicts have changed. Review the list and confirm again.'),
                ])->redirectTo(route('warehouses.transfer-conflicts', $root));
            }

            $reversed = [];
            foreach ($entries as $entry) {
                if ($entry instanceof WarehouseTransfer) {
                    $warehouse->deleteTransfer($entry, deactivate: true);

                    continue;
                }

                abort_unless(auth()->user()->canAny(['invoices.group-action', 'invoices.*']), 403);
                if ($entry instanceof AncillaryCost) {
                    $validation = AncillaryCostService::getChangeStatusValidation($entry);
                    if (! $validation['allowed']) {
                        throw ValidationException::withMessages(['ancillary_cost' => $validation['reason']]);
                    }
                    app(AncillaryCostService::class)->changeAncillaryCostStatus($entry, 'unapprove');
                } else {
                    app(InvoiceService::class)->unapproveConflictDependent($entry, $reversed);
                    $reversed[] = $entry->id;
                }
                $entry->forceFill(['status' => InvoiceStatus::APPROVED_INACTIVE])->save();
            }

            $warehouse->deleteTransfer($root);
        }, 5);
    }
}
