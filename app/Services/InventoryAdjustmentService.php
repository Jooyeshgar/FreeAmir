<?php

namespace App\Services;

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Enums\SubjectType;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentService
{
    public function __construct(private readonly FiscalYearMutationGuard $fiscalYearGuard, private readonly WarehouseService $warehouseService) {}

    public function approve(InventoryAdjustment $adjustment, User $user): void
    {
        DB::transaction(function () use ($adjustment, $user): void {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($adjustment->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);

            $adjustment = InventoryAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->approved_at !== null) {
                return;
            }

            $approvedAt = now();
            if (! $approvedAt->betweenIncluded(...$fiscalYear->range())) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('The approval date must be within the selected fiscal year.'),
                ]);
            }

            $product = $adjustment->product()->lockForUpdate()->firstOrFail();
            $quantity = (float) $adjustment->quantity;
            $adjustment->stock_before = $product->quantity;

            if ($adjustment->destination === AdjustmentOption::DAMAGED_WAREHOUSE) {
                $destination = Warehouse::query()->where('code', 'DAMAGED')->first();
                if ($destination === null) {
                    throw ValidationException::withMessages([
                        'destination' => __('The damaged warehouse is missing in this fiscal year.'),
                    ]);
                }

                $transfer = $this->warehouseService->transfer(
                    $product, $adjustment->warehouse, $destination, $quantity,
                    __('Inventory Adjustment').' #'.$adjustment->id.' · '.$adjustment->reason->label(),
                );
                $adjustment->warehouseTransfer()->associate($transfer);
                $adjustment->unit_cost = $transfer->unit_cost;
                $stocks = WarehouseProductStock::query()->where('product_id', $product->id)
                    ->whereIn('warehouse_id', [$adjustment->warehouse_id, $destination->id])->pluck('quantity', 'warehouse_id');
                $adjustment->source_stock_before = (float) $stocks[$adjustment->warehouse_id] + $quantity;
                $adjustment->destination_stock_before = (float) $stocks[$destination->id] - $quantity;
            } else {
                $this->postLoss($adjustment, $product, $quantity, $user, $approvedAt->toDateString());
            }

            $adjustment->approver()->associate($user);
            $adjustment->approved_at = $approvedAt;
            $adjustment->save();
        }, 5);
    }

    private function postLoss(InventoryAdjustment $adjustment, Product $product, float $quantity, User $user, string $date): void
    {
        $stock = WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $adjustment->warehouse_id)->lockForUpdate()->first();

        if ($stock === null || (float) $stock->quantity < $quantity || (float) $product->quantity < $quantity) {
            throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
        }

        $expense = $adjustment->expenseSubject;
        if ($expense === null || ! $product->inventorySubject || $expense->is($product->inventorySubject) || $expense->is_permanent
            || ! in_array($expense->type, [SubjectType::DEBTOR, SubjectType::BOTH], true) || $expense->children()->exists()) {
            throw ValidationException::withMessages(['expense_subject_id' => __('Select a valid expense account for this loss.')]);
        }

        $adjustment->unit_cost = $product->average_cost ?? 0;
        $amount = round($quantity * (float) $adjustment->unit_cost, 2);
        if ($amount < 0 || $amount > 999999999999.99) {
            throw ValidationException::withMessages(['quantity' => __('The inventory adjustment amount is outside the supported range.')]);
        }

        $adjustment->source_stock_before = $stock->quantity;
        $description = $product->name.' · '.$adjustment->reason->label();

        DocumentService::createDocument($user, [
            'title' => __('Inventory Adjustment').' #'.$adjustment->id,
            'date' => $date,
            'fiscal_year_id' => $adjustment->fiscal_year_id,
            'documentable' => $adjustment,
            'approved_at' => $date,
            'approver_id' => $user->id,
        ], [
            ['subject_id' => $expense->id, 'value' => -$amount, 'desc' => $description, 'user_id' => $user->id],
            ['subject_id' => $product->inventory_subject_id, 'value' => $amount, 'desc' => $description, 'user_id' => $user->id],
        ]);

        $stock->decrement('quantity', $quantity);
        $product->decrement('quantity', $quantity);
    }
}
