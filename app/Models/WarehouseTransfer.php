<?php

namespace App\Models;

use App\Models\Scopes\FiscalYearScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseTransfer extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'product_id',
        'from_warehouse_id',
        'to_warehouse_id',
        'quantity',
        'unit_cost',
        'description',
        'transferred_by',
        'transferred_at',
        'stock_before',
        'source_stock_before',
        'destination_stock_before',
        'source_cost_before',
        'destination_cost_before',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'transferred_at' => 'date',
        'stock_before' => 'decimal:2',
        'source_stock_before' => 'decimal:2',
        'destination_stock_before' => 'decimal:2',
        'source_cost_before' => 'decimal:2',
        'destination_cost_before' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new FiscalYearScope);

        static::creating(function (WarehouseTransfer $transfer) {
            $transfer->fiscal_year_id ??= getActiveFiscalYear();
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function transferor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }
}
