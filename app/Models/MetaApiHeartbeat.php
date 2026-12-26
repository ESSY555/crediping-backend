<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaApiHeartbeat extends Model
{
    protected $fillable = [
        'component', 'status', 'last_success_at', 'last_failure_at',
        'last_error', 'success_count', 'failure_count',
    ];

    protected function casts(): array
    {
        return [
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }
}
