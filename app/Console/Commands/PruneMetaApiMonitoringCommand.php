<?php

namespace App\Console\Commands;

use App\Models\MetaApiAlert;
use App\Models\MetaApiRequest;
use Illuminate\Console\Command;

class PruneMetaApiMonitoringCommand extends Command
{
    protected $signature = 'meta-api:prune';

    protected $description = 'Delete Meta API monitoring records older than the configured retention window';

    public function handle(): int
    {
        $days = max(7, (int) config('meta_api.retention_days', 30));
        $cutoff = now()->subDays($days);

        $requests = MetaApiRequest::query()->where('created_at', '<', $cutoff)->delete();
        $alerts = MetaApiAlert::query()->where('created_at', '<', $cutoff)->where('status', '!=', 'open')->delete();

        $this->info("Pruned {$requests} request record(s) and {$alerts} alert(s).");

        return self::SUCCESS;
    }
}
