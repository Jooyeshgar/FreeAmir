<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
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

    public function transfer(Product $product, Warehouse $from, Warehouse $to, float $quantity, ?string $description = null, ?string $date = null, bool $preserveSourceCost = false, ?InventoryAdjustment $adjustment = null): WarehouseTransfer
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

        return DB::transaction(function () use ($product, $from, $to, $quantity, $description, $date, $preserveSourceCost, $adjustment) {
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
            if (! $preserveSourceCost && $unitCost <= 0) {
                $unitCost = (float) $product->average_cost;
                if ($unitCost > 0) {
                    $source->average_cost = $unitCost;
                    $source->save();
                }
            }

            if ($adjustment !== null) {
                $unitCost = (float) ($adjustment->unit_cost ?? $unitCost);
                $source->average_cost = self::remainingAverageCost((float) $source->quantity, (float) $source->average_cost, $quantity, $unitCost);
            }
            $source->quantity = (float) $source->quantity - $quantity;
            $source->save();
            $destinationQuantityBefore = (float) $destination->quantity;
            $destinationCostBefore = (float) $destination->average_cost;
            $destination->quantity = $destinationQuantityBefore + $quantity;
            if ($adjustment !== null) {
                $destinationValue = round($destinationQuantityBefore * $destinationCostBefore, 2) + round($quantity * $unitCost, 2);
                $destination->average_cost = self::roundedAverageCost((float) $destination->quantity, $destinationValue);
            } else {
                $destination->average_cost = $destination->quantity > 0
                    ? (($destinationQuantityBefore * $destinationCostBefore) + ($quantity * $unitCost)) / (float) $destination->quantity
                    : $unitCost;
            }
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
            ]);

            if ($adjustment === null) {
                InventoryAdjustmentService::recordWarehouseTransfer($transfer, stockSnapshot: $stockSnapshot);
            } else {
                $adjustment->warehouseTransfer()->associate($transfer);
                $adjustment->save();
            }

            return $transfer;
        });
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

    private static function roundedAverageCost(float $quantity, float $value): float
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
