<?php

namespace App\Services;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseService
{
    public function create(array $data): Warehouse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($data['fiscal_year_id'] ?? getActiveFiscalYear());

        return Warehouse::create($data);
    }

    public function update(Warehouse $warehouse, array $data): Warehouse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($warehouse, $data['fiscal_year_id'] ?? null);

        $warehouse->update($data);

        return $warehouse;
    }

    public function transfer(Product $product, Warehouse $from, Warehouse $to, float $quantity, ?string $description = null, ?string $date = null): WarehouseTransfer
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product);

        app(FiscalYearMutationGuard::class)->ensureOpen($from);
        app(FiscalYearMutationGuard::class)->ensureOpen($to);

        if ((int) $product->fiscal_year_id !== (int) $from->fiscal_year_id || (int) $from->fiscal_year_id !== (int) $to->fiscal_year_id) {
            throw ValidationException::withMessages(['from_warehouse_id' => __('The product and warehouses must belong to the same company.')]);
        }

        if ($from->is($to)) {
            throw ValidationException::withMessages(['to_warehouse_id' => __('The source and destination warehouses must be different.')]);
        }

        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => __('The quantity must be greater than zero.')]);
        }

        return DB::transaction(function () use ($product, $from, $to, $quantity, $description, $date) {
            $fiscalYear = FiscalYear::query()->whereKey($product->fiscal_year_id)->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $stocks = $this->lockedStocks($product, $from, $to);
            $source = $stocks->get($from->id);
            $destination = $stocks->get($to->id);
            if ((float) $source->quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
            }

            $source->quantity = (float) $source->quantity - $quantity;
            $source->save();
            $destination->quantity = (float) $destination->quantity + $quantity;
            $destination->save();

            $transfer = WarehouseTransfer::create([
                'fiscal_year_id' => $product->fiscal_year_id,
                'product_id' => $product->id,
                'from_warehouse_id' => $from->id,
                'to_warehouse_id' => $to->id,
                'quantity' => $quantity,
                'description' => $description,
                'last_document_id' => Document::max('id') ?? 0,
                'posting_order' => $this->nextPostingOrder($product->fiscal_year_id),
                'transferred_by' => auth()->id(),
                'transferred_at' => $date ?? now()->toDateString(),
            ]);

            // Current balances include future receipts. Replay when inserting before another movement.
            $nextDay = $transfer->transferred_at->copy()->addDay()->toDateString();
            if ($transfer->transferred_at->lt(today())
                || WarehouseTransfer::where('product_id', $product->id)->where('is_active', true)
                    ->where('transferred_at', '>=', $nextDay)->exists()
                || $product->invoiceItems()->whereHas('invoice', fn ($query) => $query
                    ->where('status', InvoiceStatus::APPROVED)->where('date', '>=', $nextDay))->exists()) {
                ProductService::recalculateQuantity($product, validateOnly: true, postingTransfer: $transfer);
            }

            return $transfer;
        });
    }

    public static function postedAt(WarehouseTransfer $transfer): CarbonInterface
    {
        return $transfer->reactivated_at ?? $transfer->created_at ?? $transfer->transferred_at;
    }

    public static function postedAfterDocument(CarbonInterface $at, int $documentId): \Closure
    {
        return self::postedAfter($at, fn ($same) => $same->whereNull('last_document_id')->orWhere('last_document_id', '>=', $documentId));
    }

    public static function postedAfter(CarbonInterface $at, \Closure $sameSecond): \Closure
    {
        $postedAt = 'COALESCE(reactivated_at, created_at, transferred_at)';

        return fn (Builder $query) => $query->where(fn ($later) => $later->whereRaw("$postedAt > ?", [$at])
            ->orWhere(fn ($same) => $same->whereRaw("$postedAt = ?", [$at])->where($sameSecond)));
    }

    public static function transfersAwaitingActivation(): Builder
    {
        return WarehouseTransfer::where('is_active', false)->orderBy('transferred_at')
            ->orderByRaw('COALESCE(posting_order, id)')->orderBy('id');
    }

    public function activateTransfer(WarehouseTransfer $transfer): void
    {
        abort_unless(auth()->user()?->canAny(['warehouses.transfer-activate', 'warehouses.*']), 403);

        DB::transaction(function () use ($transfer): void {
            $year = FiscalYear::lockForUpdate()->findOrFail($transfer->fiscal_year_id);
            app(FiscalYearMutationGuard::class)->ensureOpen($year);
            $product = Product::lockForUpdate()->findOrFail($transfer->product_id);
            $transfer = WarehouseTransfer::lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->is_active) {
                return;
            }

            $stocks = $this->lockedStocks($product, $transfer->fromWarehouse, $transfer->toWarehouse);
            $source = $stocks->get($transfer->from_warehouse_id);
            if ((float) $source->quantity < (float) $transfer->quantity) {
                throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
            }

            $source->decrement('quantity', $transfer->quantity);
            $stocks->get($transfer->to_warehouse_id)->increment('quantity', $transfer->quantity);
            $transfer->update([
                'is_active' => true,
                'reactivated_at' => now(),
                'last_document_id' => Document::max('id') ?? 0,
                'posting_order' => $this->nextPostingOrder($transfer->fiscal_year_id),
            ]);
            ProductService::recalculateQuantity($product, validateOnly: true, postingTransfer: $transfer);
        }, 5);
    }

    // The fiscal-year row is locked by both callers.
    private function nextPostingOrder(int $fiscalYearId): int
    {
        return (int) WarehouseTransfer::where('fiscal_year_id', $fiscalYearId)
            ->selectRaw('MAX(COALESCE(posting_order, id)) as maximum')->value('maximum') + 1;
    }

    public function deleteTransfer(WarehouseTransfer $transfer, bool $deactivate = false): void
    {
        DB::transaction(function () use ($transfer, $deactivate): void {
            $fiscalYear = FiscalYear::query()->whereKey($transfer->fiscal_year_id)->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
            $product = Product::query()->whereKey($transfer->product_id)->lockForUpdate()->firstOrFail();
            $transfer = WarehouseTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if (! $transfer->is_active) {
                if (! $deactivate) {
                    $transfer->delete();
                }

                return;
            }
            if (app(TransferConflictService::class)->direct($transfer)->isNotEmpty()) {
                throw ValidationException::withMessages(['quantity' => __('This transfer cannot be deleted after subsequent stock movements in either warehouse.')]);
            }

            if ($deactivate) {
                $transfer->update(['is_active' => false]);
            } else {
                $transfer->delete();
            }
            $this->recalculateAfterTransferRemoval($product, [$transfer]);
        }, 5);
    }

    /** Net quantities to add back per warehouse, without temporary shortages between reversals. */
    public function reversalDeltas(Product $product, iterable $removedTransfers, iterable $removedInvoices): array
    {
        $deltas = [];
        foreach ($removedTransfers as $transfer) {
            $quantity = (float) $transfer->quantity;
            $deltas[$transfer->from_warehouse_id] = ($deltas[$transfer->from_warehouse_id] ?? 0.0) + $quantity;
            $deltas[$transfer->to_warehouse_id] = ($deltas[$transfer->to_warehouse_id] ?? 0.0) - $quantity;
        }

        $fallbackWarehouseId = null;
        foreach ($removedInvoices as $invoice) {
            if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
                foreach ($invoice->inventoryAdjustments->where('product_id', $product->id) as $line) {
                    if ($line->destination !== InventoryAdjustmentReason::LOSS) {
                        continue;
                    }
                    $quantity = (float) $line->quantity;
                    $deltas[$line->warehouse_id] = ($deltas[$line->warehouse_id] ?? 0.0) + $quantity;
                }

                continue;
            }

            $quantity = (float) $invoice->items
                ->where('itemable_type', Product::class)
                ->where('itemable_id', $product->id)
                ->sum('quantity');
            if ($quantity == 0.0) {
                continue;
            }

            $warehouseId = $invoice->warehouse_id ?? ($fallbackWarehouseId ??= ProductService::fallbackWarehouseId($product->fiscal_year_id));
            if (! $warehouseId) {
                throw ValidationException::withMessages(['warehouse_id' => __('The selected warehouse is invalid.')]);
            }
            $incoming = in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true);
            $delta = $incoming ? -$quantity : $quantity;
            $deltas[$warehouseId] = ($deltas[$warehouseId] ?? 0.0) + $delta;
        }

        return $deltas;
    }

    private function matchesHistory(Product $product, array $deltas, Collection $invoices): bool
    {
        if ($invoices->isEmpty()) {
            return false;
        }

        // Transfers redistribute units without changing the product total. A nonzero
        // difference represents stock that invoice replay cannot reconstruct.
        $reverse = $this->reversalDeltas($product, [], $invoices);

        return round($product->quantity + array_sum($deltas) + array_sum($reverse), 2) == 0;
    }

    private function restoreLegacySaleSnapshots(Product $product, Collection $history, Collection $removedInvoices): void
    {
        // Sales in other warehouses can remain approved.
        // Follow the same date/id order as InvoiceService::shiftLaterSellSnapshots, updating each item once.
        $sales = $history->where('invoice_type', InvoiceType::SELL);
        if ($sales->isEmpty()) {
            return;
        }

        $removed = $removedInvoices->keyBy('id');
        $pending = [];
        $delta = 0.0;
        foreach ($sales->concat($removed)->sortBy([['date', 'asc'], ['id', 'asc']]) as $invoice) {
            if ($removed->has($invoice->id)) {
                $pending[] = $invoice;

                continue;
            }

            if ($pending !== []) {
                $delta += array_sum($this->reversalDeltas($product, [], $pending));
                $pending = [];
            }

            if (round($delta, 2) != 0.0) {
                foreach ($invoice->items as $item) {
                    $item->update(['quantity_at' => round($item->quantity_at + $delta, 2)]);
                }
            }
        }
    }

    private function restoredAverageCost(Product $product, Collection $removedInvoices): float
    {
        // A sale preserves the average. A loss stores its pre-posting cost until its document is removed.
        foreach ($removedInvoices->sortBy('document_id') as $invoice) {
            if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
                $loss = $invoice->inventoryAdjustments->where('product_id', $product->id)
                    ->firstWhere('destination', InventoryAdjustmentReason::LOSS);
                if (! $loss) {
                    continue;
                }
                $cost = $loss->product_cost_before;
            } elseif ($invoice->invoice_type === InvoiceType::SELL) {
                $cost = $invoice->items->where('itemable_type', Product::class)->firstWhere('itemable_id', $product->id)?->cog_after;
            } else {
                // A purchase stores only its resulting average. Never infer the prior cost from its unit price.
                $history = CostOfGoodsService::averageCostHistory($product);
                $cost = $history === [] ? null : end($history);
            }

            if ($cost === null) {
                throw ValidationException::withMessages(['average_cost' => __('Cannot restore the previous average cost of product :name from its inventory history.', ['name' => $product->name])]);
            }

            return (float) $cost;
        }

        return (float) $product->average_cost;
    }

    /** Restore stock after removing active transfers, within the caller's transaction. */
    public function recalculateAfterTransferRemoval(Product $product, iterable $removedTransfers, Collection $removedInvoices = new Collection): void
    {
        $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $deltas = $this->reversalDeltas($product, $removedTransfers, $removedInvoices);
        $history = Invoice::where('status', InvoiceStatus::APPROVED)
            ->withWhereHas('items', fn ($query) => $query->where('itemable_type', Product::class)->where('itemable_id', $product->id))
            ->with('inventoryAdjustments')->get();
        if ($this->matchesHistory($product, $deltas, $history)) {
            ProductService::recalculateQuantity($product, allowExistingTransferShortages: true);

            return;
        }

        if ($deltas !== []) {
            $warehouses = Warehouse::whereKey(array_keys($deltas))->orderBy('id')->get();
            $stocks = $this->lockedStocks($product, ...$warehouses);
            foreach ($deltas as $warehouseId => $delta) {
                if (round($delta, 2) == 0.0) {
                    continue;
                }
                $stock = $stocks->get($warehouseId);
                $after = round((float) $stock->quantity + $delta, 2);
                if (! $product->oversell && $delta < 0 && $after < 0) {
                    throw ValidationException::withMessages([
                        'quantity' => __('The selected warehouse does not have enough stock for product :name (code: :code).', [
                            'name' => $product->name,
                            'code' => $product->code,
                        ]),
                    ]);
                }
                $stock->quantity = $after;
                $stock->save();
            }
        }

        if ($removedInvoices->isNotEmpty()) {
            $this->restoreLegacySaleSnapshots($product, $history, $removedInvoices);
            $product->quantity = round((float) $product->quantity + array_sum($deltas), 2);
            $product->average_cost = $product->quantity == 0.0 ? 0.0 : $this->restoredAverageCost($product, $removedInvoices);
            $product->save();
        }
    }

    public static function remainingAverageCost(float $quantityBefore, float $averageCost, float $quantity, float $unitCost): float
    {
        $remainingQuantity = round($quantityBefore - $quantity, 2);
        $remainingValue = round($quantityBefore * $averageCost, 2) - round($quantity * $unitCost, 2);

        return self::roundedAverageCost($remainingQuantity, $remainingValue);
    }

    public static function stockValueRoundingDifference(float $quantity, float $value): float
    {
        $value = round($value, 2);
        if ($quantity <= 0 || $value < 0) {
            return 0.0;
        }

        $average = round($value / $quantity, 2);

        return round($quantity * $average, 2) - $value;
    }

    public static function roundedAverageCost(float $quantity, float $value): float
    {
        $value = round($value, 2);
        if ($quantity < 0 || $value < 0 || ($quantity === 0.0 && $value !== 0.0)) {
            throw ValidationException::withMessages(['unit_cost' => __('The unit cost must preserve the value of the remaining stock.')]);
        }

        return $quantity > 0 ? round($value / $quantity, 2) : 0.0;
    }

    private function lockedStocks(Product $product, Warehouse ...$warehouses)
    {
        $warehouseIds = collect($warehouses)->pluck('id')->sort()->values();

        foreach ($warehouseIds as $warehouseId) {
            WarehouseProductStock::firstOrCreate(
                ['product_id' => $product->id, 'warehouse_id' => $warehouseId],
                ['quantity' => 0]
            );
        }

        return WarehouseProductStock::query()
            ->where('product_id', $product->id)
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('warehouse_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('warehouse_id');
    }
}
