<?php

namespace App\Models;

use App\Models\Scopes\FiscalYearScope;
use Illuminate\Database\Eloquent\Model;

class Config extends Model
{
    public const OPERATION_LOCK_CATEGORY = 'operation_lock';

    public $timestamps = false;

    protected $fillable = [
        'key',
        'value',
        'desc',
        'type',
        'category',
        'fiscal_year_id',
    ];

    public static function booted(): void
    {
        static::addGlobalScope(new FiscalYearScope);
        static::addGlobalScope('operationLocks', fn ($query) => $query->where('category', '!=', self::OPERATION_LOCK_CATEGORY));
    }
}
