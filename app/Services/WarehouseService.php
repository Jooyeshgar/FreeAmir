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
            $stocks = $this->lockedStocks($product, $from, $to);
            $source = $stocks->get($from->id);
            $destination = $stocks->get($to->id);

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

            if ($adjustment?->unit_cost !== null && (float) $adjustment->unit_cost !== $unitCost) {
                $unitCost = (float) $adjustment->unit_cost;
                $source->average_cost = self::remainingAverageCost((float) $source->quantity, (float) $source->average_cost, $quantity, $unitCost);
            }
            $source->quantity = (float) $source->quantity - $quantity;
            $source->save();
            $destinationQuantityBefore = (float) $destination->quantity;
            $destination->quantity = $destinationQuantityBefore + $quantity;
            $destination->average_cost = $destination->quantity > 0
                ? (($destinationQuantityBefore * (float) $destination->average_cost) + ($quantity * $unitCost)) / (float) $destination->quantity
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
            ]);

            if ($adjustment === null) {
                InventoryAdjustmentService::recordWarehouseTransfer($transfer);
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
        if ($remainingValue < 0 || ($remainingQuantity === 0.0 && $remainingValue !== 0.0)) {
            throw ValidationException::withMessages(['unit_cost' => __('The unit cost must preserve the value of the remaining stock.')]);
        }

        return $remainingQuantity > 0 ? $remainingValue / $remainingQuantity : 0;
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
