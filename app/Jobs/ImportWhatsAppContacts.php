<?php

namespace App\Jobs;

use App\Services\WhatsAppContactSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportWhatsAppContacts implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;
    public int $backoff = 10;

    public function __construct(public int $runId)
    {
        $this->onQueue('default');
    }

    public function handle(WhatsAppContactSyncService $sync): void
    {
        $sync->processRun($this->runId);
    }

    public function failed(?Throwable $e): void
    {
        app(WhatsAppContactSyncService::class)->failRun($this->runId, $e?->getMessage());
    }
}
