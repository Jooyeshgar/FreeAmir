<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Document;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

        return FiscalYearOperationLockService::transaction((int) $product->fiscal_year_id, function () use ($product, $from, $to, $quantity, $description, $date) {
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

        FiscalYearOperationLockService::transaction((int) $transfer->fiscal_year_id, function () use ($transfer): void {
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
        }, attempts: 5);
    }

    // Both callers hold the fiscal-year inventory posting lock.
    private function nextPostingOrder(int $fiscalYearId): int
    {
        return (int) WarehouseTransfer::where('fiscal_year_id', $fiscalYearId)
            ->selectRaw('MAX(COALESCE(posting_order, id)) as maximum')->value('maximum') + 1;
    }

    public function deleteTransfer(WarehouseTransfer $transfer, bool $deactivate = false): void
    {
        FiscalYearOperationLockService::transaction((int) $transfer->fiscal_year_id, function () use ($transfer, $deactivate): void {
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

            $stocks = $this->lockedStocks($product, $transfer->fromWarehouse, $transfer->toWarehouse);
            $destination = $stocks->get($transfer->to_warehouse_id);
            $quantity = (float) $transfer->quantity;
            // Reconstruct inconsistent warehouse balances without changing product valuation.
            $rebuild = (float) $destination->quantity < $quantity
                || round((float) $product->warehouseStocks()->sum('quantity'), 2) !== round((float) $product->quantity, 2);

            if (! $rebuild) {
                $stocks->get($transfer->from_warehouse_id)->increment('quantity', $quantity);
                $destination->decrement('quantity', $quantity);
            }
            if ($deactivate) {
                $transfer->update(['is_active' => false]);
            } else {
                $transfer->delete();
            }
            if ($rebuild) {
                ProductService::recalculateQuantity($product, allowExistingTransferShortages: true, warehouseOnly: true);
            }
        }, attempts: 5);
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
