<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaApiRequest extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'business_id', 'whatsapp_connection_id', 'waba_id', 'phone_number_id',
        'method', 'endpoint', 'family', 'priority', 'http_status', 'success',
        'rate_limited', 'cache_hit', 'attempt', 'duration_ms', 'error_code',
        'error_message', 'recovery_status', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'rate_limited' => 'boolean',
            'cache_hit' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConnection::class, 'whatsapp_connection_id');
    }
}
