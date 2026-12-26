<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaApiUsageSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'family', 'scope_type', 'scope_key', 'call_count', 'total_cputime',
        'total_time', 'usage_percent', 'estimated_time_to_regain', 'raw', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'recorded_at' => 'datetime',
        ];
    }
}
