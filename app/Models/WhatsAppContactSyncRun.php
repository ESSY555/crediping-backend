<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppContactSyncRun extends Model
{
    use BelongsToBusiness;

    protected $table = 'whatsapp_contact_sync_runs';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_COMPLETED_WITH_FAILURES = 'completed_with_failures';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'whatsapp_connection_id', 'started_by', 'status', 'started_at', 'completed_at',
        'contacts_received', 'eligible_count', 'processed_count', 'imported_count',
        'skipped_existing_count', 'excluded_count', 'failed_count', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConnection::class, 'whatsapp_connection_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_PROCESSING], true);
    }
}
