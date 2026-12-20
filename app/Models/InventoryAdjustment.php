<?php

namespace App\Models;

use App\Enums\InventoryAdjustmentReason;
use App\Models\Scopes\FiscalYearScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class InventoryAdjustment extends Model
{
    protected $fillable = [
        'product_id',
        'warehouse_id',
        'quantity',
        'reason',
        'destination',
    ];

    protected $casts = [
        'reason' => InventoryAdjustmentReason::class,
        'destination' => InventoryAdjustmentReason::class,
        'product_cost_before' => 'decimal:2',
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'recovery_cost' => 'decimal:2',
        'manual_unit_cost' => 'boolean',
        'approved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new FiscalYearScope);
    }

    public function scopeApprovedLosses(Builder $query): Builder
    {
        return $query->where('destination', InventoryAdjustmentReason::LOSS)->whereNotNull('approved_at');
    }

    public function inventoryUnitCost(?float $unitCost = null): float
    {
        return max($unitCost ?? (float) $this->unit_cost, (float) $this->recovery_cost);
    }

    public function productAverageAfterLoss(): float
    {
        $quantityBefore = (float) $this->invoice->items()->where('itemable_id', $this->product_id)->where('itemable_type', Product::class)->value('quantity_at');
        $remainingQuantity = $quantityBefore - (float) $this->quantity;
        $valueBefore = $quantityBefore * (float) $this->product_cost_before;
        if ($this->manual_unit_cost !== null) {
            $valueBefore = round($valueBefore, 2);
        }
        $lossValue = round((float) $this->quantity * $this->inventoryUnitCost(), 2);

        return $remainingQuantity > 0 ? ($valueBefore - $lossValue) / $remainingQuantity : 0;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function document(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable');
    }
}
