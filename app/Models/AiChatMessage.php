<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Ai\Enums\MessageStatus;

class AiChatMessage extends Model
{
    protected $table = 'agent_conversation_messages';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'conversation_id',
        'participant_type',
        'participant_id',
        'fiscal_year_id',
        'agent',
        'role',
        'content',
        'attachments',
        'steps',
        'meta',
        'usage',
        'status',
    ];

    protected $casts = [
        'attachments' => 'array',
        'steps' => 'array',
        'meta' => 'array',
        'usage' => 'array',
        'status' => MessageStatus::class,
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class);
    }

    protected function tools(): Attribute
    {
        return Attribute::get(fn () => $this->meta['freeamir_tools'] ?? []);
    }

    protected function promptTokens(): Attribute
    {
        return Attribute::get(fn () => (int) ($this->usage['input_tokens'] ?? 0));
    }

    protected function completionTokens(): Attribute
    {
        return Attribute::get(fn () => (int) ($this->usage['output_tokens'] ?? 0));
    }

    protected function failed(): Attribute
    {
        return Attribute::get(fn () => $this->status === MessageStatus::Failed);
    }
}
