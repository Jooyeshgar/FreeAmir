<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExternalMcpServer extends Model
{
    protected $fillable = [
        'name',
        'url',
        'secret_credentials',
        'enabled',
        'synced_at',
    ];

    protected $hidden = [
        'secret_credentials',
    ];

    protected $casts = [
        'secret_credentials' => 'encrypted:array',
        'enabled' => 'boolean',
        'synced_at' => 'datetime',
    ];

    public function tools(): HasMany
    {
        return $this->hasMany(ExternalMcpTool::class, 'server_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(ExternalMcpGrant::class, 'server_id');
    }
}
