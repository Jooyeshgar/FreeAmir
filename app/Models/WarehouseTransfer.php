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
        'description',
        'transferred_by',
        'transferred_at',
        'is_active',
        'last_document_id',
        'reactivated_at',
        'posting_order',
    ];

    protected $attributes = ['is_active' => true];

    protected $casts = [
        'is_active' => 'boolean',
        'quantity' => 'decimal:2',
        'transferred_at' => 'date',
        'reactivated_at' => 'datetime',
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
