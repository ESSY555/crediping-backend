<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Tenant-isolated cache for Meta account reads. Keys always include the
 * business id so one workspace cannot read another workspace's cached data.
 */
class MetaApiCache
{
    public function enabled(): bool
    {
        return (bool) config('meta_api.protection_enabled', true);
    }

    public function phoneKey(?int $businessId, string $phoneNumberId): string
    {
        return 'meta:biz:' . ($businessId ?: 'none') . ':phone:' . $phoneNumberId;
    }

    public function wabaPhonesKey(?int $businessId, string $wabaId): string
    {
        return 'meta:biz:' . ($businessId ?: 'none') . ':waba-phones:' . $wabaId;
    }

    public function templatesKey(?int $businessId, string $wabaId): string
    {
        return 'meta:biz:' . ($businessId ?: 'none') . ':templates:' . $wabaId;
    }

    public function get(string $key): mixed
    {
        if (!$this->enabled()) {
            return null;
        }

        return Cache::get($key);
    }

    public function put(string $key, mixed $value, int $ttl): void
    {
        if (!$this->enabled()) {
            return;
        }

        Cache::put($key, $value, $ttl);
        app(MetaApiMonitor::class)->heartbeat('cache', true);
    }

    public function forgetPhone(?int $businessId, string $phoneNumberId): void
    {
        Cache::forget($this->phoneKey($businessId, $phoneNumberId));
    }

    public function forgetWaba(?int $businessId, ?string $wabaId, ?string $phoneNumberId = null): void
    {
        if ($wabaId) {
            Cache::forget($this->wabaPhonesKey($businessId, $wabaId));
            Cache::forget($this->templatesKey($businessId, $wabaId));
        }
        if ($phoneNumberId) {
            $this->forgetPhone($businessId, $phoneNumberId);
        }
    }
}
