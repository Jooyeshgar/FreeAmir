<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiChatMessage extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
        'company_id',
        'fiscal_year_id',
        'role',
        'content',
        'tools',
        'prompt_tokens',
        'completion_tokens',
        'failed',
    ];

    protected $casts = [
        'tools' => 'array',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'failed' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
