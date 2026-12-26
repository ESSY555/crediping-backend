<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaApiAlert extends Model
{
    protected $fillable = [
        'severity', 'type', 'title', 'description', 'endpoint', 'business_id',
        'whatsapp_connection_id', 'status', 'fingerprint', 'acknowledged_at',
        'acknowledged_by', 'resolved_at', 'resolution',
    ];

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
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
