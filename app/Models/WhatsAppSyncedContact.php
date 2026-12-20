<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppSyncedContact extends Model
{
    use BelongsToBusiness;

    protected $table = 'whatsapp_synced_contacts';

    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_IMPORTED = 'imported';
    public const STATUS_EXCLUDED = 'excluded';
    public const STATUS_INELIGIBLE = 'ineligible';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'whatsapp_connection_id', 'whatsapp_user_id', 'phone', 'phone_normalized',
        'name', 'first_name', 'username', 'import_status', 'customer_id', 'import_run_id',
        'last_action', 'removed_at', 'last_seen_at', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'removed_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConnection::class, 'whatsapp_connection_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function displayName(): string
    {
        $name = trim((string) ($this->name ?: $this->first_name ?: $this->username));

        return $name !== '' ? $name : ($this->phone ?: (string) $this->whatsapp_user_id);
    }

    public function isEligibleForImport(): bool
    {
        if ($this->removed_at || $this->import_status === self::STATUS_INELIGIBLE) {
            return false;
        }

        if (!$this->phone_normalized && !$this->whatsapp_user_id) {
            return false;
        }

        return in_array($this->import_status, [self::STATUS_PENDING, self::STATUS_FAILED, self::STATUS_EXCLUDED], true)
            && !$this->customer_id;
    }
}
