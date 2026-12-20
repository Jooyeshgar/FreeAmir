<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\AncillaryCost;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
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
            $stockSnapshot = [
                'stock_before' => $product->quantity,
                'source_stock_before' => $source->quantity,
                'destination_stock_before' => $destination->quantity,
                'source_cost_before' => $source->average_cost,
                'destination_cost_before' => $destination->average_cost,
            ];

            if ((float) $source->quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
            }

            $unitCost = (float) $source->average_cost;
            if ($unitCost <= 0) {
                $unitCost = (float) $product->average_cost;
                if ($unitCost > 0) {
                    $source->average_cost = $unitCost;
                    $source->save();
                }
            }

            $source->quantity = (float) $source->quantity - $quantity;
            $source->save();
            $destinationQuantityBefore = (float) $destination->quantity;
            $destinationCostBefore = (float) $destination->average_cost;
            $destination->quantity = $destinationQuantityBefore + $quantity;
            $destination->average_cost = $destination->quantity > 0
                ? (($destinationQuantityBefore * $destinationCostBefore) + ($quantity * $unitCost)) / (float) $destination->quantity
                : $unitCost;
            $destination->save();

            $transfer = WarehouseTransfer::create([
                'fiscal_year_id' => $product->fiscal_year_id,
                'product_id' => $product->id,
                'from_warehouse_id' => $from->id,
                'to_warehouse_id' => $to->id,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'description' => $description,
                'transferred_by' => auth()->id(),
                'transferred_at' => $date ?? now()->toDateString(),
                ...$stockSnapshot,
            ]);

            return $transfer;
        });
    }

    public function deleteTransfer(WarehouseTransfer $transfer): void
    {
        DB::transaction(function () use ($transfer): void {
            $fiscalYear = FiscalYear::query()->whereKey($transfer->fiscal_year_id)->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
            $product = Product::query()->whereKey($transfer->product_id)->lockForUpdate()->firstOrFail();
            $transfer = WarehouseTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $stocks = $this->lockedStocks($product, $transfer->fromWarehouse, $transfer->toWarehouse);
            $source = $stocks->get($transfer->from_warehouse_id);
            $destination = $stocks->get($transfer->to_warehouse_id);
            $quantity = (float) $transfer->quantity;
            $unitCost = (float) $transfer->unit_cost;

            if ((float) $destination->quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => __('The destination warehouse does not have enough stock to delete this transfer.')]);
            }

            if ($this->hasLaterStockMovements($transfer)) {
                throw ValidationException::withMessages(['quantity' => __('This transfer cannot be deleted after subsequent stock movements in either warehouse.')]);
            }

            $sourceQuantity = round((float) $source->quantity + $quantity, 2);
            $destinationQuantity = round((float) $destination->quantity - $quantity, 2);
            $sourceCost = self::roundedAverageCost($sourceQuantity, (float) $source->quantity * (float) $source->average_cost + $quantity * $unitCost);
            // The original averages also recover the cents lost when the transfer's weighted average was rounded.
            if ($transfer->source_stock_before !== null && $sourceQuantity === (float) $transfer->source_stock_before
                && (float) $source->average_cost === $unitCost) {
                $sourceCost = (float) $transfer->source_cost_before;
            }
            if ($transfer->destination_stock_before !== null && $destinationQuantity === (float) $transfer->destination_stock_before
                && (float) $destination->quantity > 0
                && (float) $destination->average_cost === round(($destinationQuantity * (float) $transfer->destination_cost_before + $quantity * $unitCost) / (float) $destination->quantity, 2)) {
                $destinationCost = (float) $transfer->destination_cost_before;
            } else {
                $destinationCost = self::roundedAverageCost($destinationQuantity, (float) $destination->quantity * (float) $destination->average_cost - $quantity * $unitCost);
            }

            $source->update(['quantity' => $sourceQuantity, 'average_cost' => $sourceCost]);
            $destination->update(['quantity' => $destinationQuantity, 'average_cost' => $destinationCost]);
            $transfer->delete();
        }, 5);
    }

    private function hasLaterStockMovements(WarehouseTransfer $transfer): bool
    {
        $warehouseIds = [$transfer->from_warehouse_id, $transfer->to_warehouse_id];
        $at = $transfer->created_at ?? $transfer->transferred_at;

        // Later postings can use the transferred stock and its valuation. Reversing the
        // earlier transfer would invalidate those postings and recorded stock snapshots.
        return WarehouseTransfer::query()->where('product_id', $transfer->product_id)
            ->where(fn ($query) => $query->whereIn('from_warehouse_id', $warehouseIds)->orWhereIn('to_warehouse_id', $warehouseIds))
            ->where(fn ($query) => $query->where('created_at', '>', $at)
                ->orWhere(fn ($sameTime) => $sameTime->where('created_at', $at)->where('id', '>', $transfer->id)))
            ->exists()
            || InventoryAdjustment::query()->where('product_id', $transfer->product_id)
                ->where(fn ($query) => $query->whereIn('warehouse_id', $warehouseIds)->orWhereIn('destination_warehouse_id', $warehouseIds))
                ->where('approved_at', '>', $at)->exists()
            || Invoice::query()->where('status', InvoiceStatus::APPROVED)
                ->where(fn ($query) => $query->whereIn('warehouse_id', $warehouseIds)->orWhereNull('warehouse_id'))
                ->whereHas('items', fn ($query) => $query->where('itemable_type', Product::class)->where('itemable_id', $transfer->product_id))
                ->whereHas('document', fn ($query) => $query->where('created_at', '>', $at))->exists()
            || AncillaryCost::query()->where('status', InvoiceStatus::APPROVED)
                ->whereHas('items', fn ($query) => $query->where('product_id', $transfer->product_id))
                ->whereHas('invoice', fn ($query) => $query->whereIn('warehouse_id', $warehouseIds)->orWhereNull('warehouse_id'))
                ->whereHas('document', fn ($query) => $query->where('updated_at', '>', $at))->exists();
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
                ['quantity' => 0, 'average_cost' => $product->average_cost ?? 0]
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
