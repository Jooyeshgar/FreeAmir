<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiRateLimit extends Model
{
    protected $fillable = [
        'company_id',
        'user_id',
        'daily_token_limit',
        'requests_per_minute',
        'is_enabled',
    ];

    protected $casts = [
        'daily_token_limit' => 'integer',
        'requests_per_minute' => 'integer',
        'is_enabled' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
