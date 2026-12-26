<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalMcpTool extends Model
{
    protected $fillable = [
        'server_id',
        'name',
        'name_hash',
        'description',
        'input_schema',
        'enabled',
    ];

    protected $casts = [
        'input_schema' => 'array',
        'enabled' => 'boolean',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(ExternalMcpServer::class, 'server_id');
    }
}
