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
        'destination_warehouse_id',
        'expense_subject_id',
        'quantity',
        'reason',
        'destination',
    ];

    protected $casts = [
        'reason' => InventoryAdjustmentReason::class,
        'destination' => InventoryAdjustmentReason::class,
        'stock_before' => 'decimal:2',
        'product_cost_before' => 'decimal:2',
        'source_stock_before' => 'decimal:2',
        'destination_stock_before' => 'decimal:2',
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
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

    // Adjustments recorded from existing transfers have no pre-transfer stock snapshot.
    public function scopeRecordedWarehouseTransfers(Builder $query): Builder
    {
        return $query->whereNotNull('warehouse_transfer_id')->whereNull('stock_before');
    }

    public function isRecordedWarehouseTransfer(): bool
    {
        return $this->warehouse_transfer_id !== null && $this->stock_before === null;
    }

    public function productAverageAfterLoss(): float
    {
        $remainingQuantity = (float) $this->stock_before - (float) $this->quantity;
        $valueBefore = (float) $this->stock_before * (float) $this->product_cost_before;
        if ($this->manual_unit_cost !== null) {
            $valueBefore = round($valueBefore, 2);
        }
        $lossValue = round((float) $this->quantity * (float) $this->unit_cost, 2);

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

    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    public function expenseSubject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function warehouseTransfer(): BelongsTo
    {
        return $this->belongsTo(WarehouseTransfer::class);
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
