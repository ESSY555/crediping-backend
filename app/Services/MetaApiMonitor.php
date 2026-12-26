<?php

namespace App\Services;

use App\Models\MetaApiAlert;
use App\Models\MetaApiHeartbeat;
use App\Models\MetaApiRequest;
use App\Models\MetaApiUsageSnapshot;
use App\Models\WhatsAppConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records Meta Graph usage from response headers and request outcomes.
 * Failures here must never interrupt WhatsApp messaging.
 */
class MetaApiMonitor
{
    public function enabled(): bool
    {
        return (bool) config('meta_api.monitoring_enabled', true);
    }

    public function recordSuccess(array $context, Response $response, int $durationMs, int $attempt, bool $cacheHit = false): void
    {
        $this->safe(function () use ($context, $response, $durationMs, $attempt, $cacheHit) {
            $this->captureUsage($response, $context);
            $this->storeRequest($context, [
                'http_status' => $response->status(),
                'success' => true,
                'rate_limited' => false,
                'cache_hit' => $cacheHit,
                'attempt' => $attempt,
                'duration_ms' => $durationMs,
                'recovery_status' => $attempt > 1 ? 'recovered' : 'none',
            ]);
            $this->heartbeat('monitoring', true);
        });
    }

    public function recordFailure(array $context, ?Response $response, int $durationMs, int $attempt, string $message, ?string $errorCode = null, bool $rateLimited = false): void
    {
        $this->safe(function () use ($context, $response, $durationMs, $attempt, $message, $errorCode, $rateLimited) {
            if ($response) {
                $this->captureUsage($response, $context);
            }
            $this->storeRequest($context, [
                'http_status' => $response?->status(),
                'success' => false,
                'rate_limited' => $rateLimited,
                'cache_hit' => false,
                'attempt' => $attempt,
                'duration_ms' => $durationMs,
                'error_code' => $errorCode,
                'error_message' => $this->sanitize($message),
                'recovery_status' => 'open',
            ]);

            if ($rateLimited) {
                $this->alert('critical', 'rate_limit', 'Meta rate limit reached', $this->sanitize($message), $context);
            } elseif (in_array((int) $errorCode, [190, 10, 200], true) || in_array($response?->status(), [401, 403], true)) {
                $this->alert('critical', 'authentication', 'Meta authentication failed', $this->sanitize($message), $context);
            } else {
                $this->maybeRepeatedFailureAlert($context, $this->sanitize($message));
            }
            $this->heartbeat('monitoring', true);
        });
    }

    public function recordCacheHit(array $context): void
    {
        $this->safe(function () use ($context) {
            $this->storeRequest($context, [
                'http_status' => 200,
                'success' => true,
                'rate_limited' => false,
                'cache_hit' => true,
                'attempt' => 1,
                'duration_ms' => 0,
                'recovery_status' => 'none',
            ]);
            $this->heartbeat('cache', true);
        });
    }

    public function heartbeat(string $component, bool $ok, ?string $error = null): void
    {
        $this->safe(function () use ($component, $ok, $error) {
            $row = MetaApiHeartbeat::query()->firstOrNew(['component' => $component]);
            $row->status = $ok ? 'active' : 'error';
            if ($ok) {
                $row->last_success_at = now();
                $row->success_count = (int) $row->success_count + 1;
            } else {
                $row->last_failure_at = now();
                $row->failure_count = (int) $row->failure_count + 1;
                $row->last_error = $error ? $this->sanitize($error) : $row->last_error;
            }
            $row->save();
        });
    }

    public function alert(string $severity, string $type, string $title, string $description, array $context = []): void
    {
        $this->safe(function () use ($severity, $type, $title, $description, $context) {
            $fingerprint = sha1($type . '|' . ($context['endpoint'] ?? '') . '|' . ($context['business_id'] ?? '') . '|' . ($context['family'] ?? '') . '|' . $severity);
            $existing = MetaApiAlert::query()
                ->where('fingerprint', $fingerprint)
                ->whereIn('status', ['open', 'acknowledged'])
                ->where('created_at', '>=', now()->subHour())
                ->first();
            if ($existing) {
                return;
            }

            MetaApiAlert::query()->create([
                'severity' => $severity,
                'type' => $type,
                'title' => $title,
                'description' => mb_substr($description, 0, 500),
                'endpoint' => $context['endpoint'] ?? null,
                'business_id' => $context['business_id'] ?? null,
                'whatsapp_connection_id' => $context['connection_id'] ?? null,
                'status' => 'open',
                'fingerprint' => $fingerprint,
            ]);
        });
    }

    public function currentUsage(): array
    {
        $snapshots = MetaApiUsageSnapshot::query()->orderByDesc('usage_percent')->get();
        $app = $snapshots->first(fn ($row) => $row->scope_type === 'app');
        $highest = $snapshots->max('usage_percent');

        return [
            'app' => $app,
            'snapshots' => $snapshots,
            'highest_percent' => $highest !== null ? (int) $highest : null,
            'status' => $this->statusFor($highest !== null ? (int) $highest : null),
        ];
    }

    public function statusFor(?int $percent): string
    {
        if ($percent === null) {
            return 'unavailable';
        }

        $t = config('meta_api.thresholds');
        if ($percent >= (int) $t['emergency']) {
            return 'emergency';
        }
        if ($percent >= (int) $t['critical']) {
            return 'critical';
        }
        if ($percent >= (int) $t['warning']) {
            return 'warning';
        }
        if ($percent >= (int) $t['moderate']) {
            return 'moderate';
        }

        return 'healthy';
    }

    public function latestUsagePercent(?string $family = null, ?string $wabaId = null): ?int
    {
        $values = [];
        $app = MetaApiUsageSnapshot::query()->where('scope_type', 'app')->max('usage_percent');
        if ($app !== null) {
            $values[] = (int) $app;
        }
        if ($family) {
            $familyUsage = MetaApiUsageSnapshot::query()->where('family', $family)->max('usage_percent');
            if ($familyUsage !== null) {
                $values[] = (int) $familyUsage;
            }
        }
        if ($wabaId) {
            $wabaUsage = MetaApiUsageSnapshot::query()->where('scope_key', $wabaId)->max('usage_percent');
            if ($wabaUsage !== null) {
                $values[] = (int) $wabaUsage;
            }
        }
        $cached = Cache::get('meta:usage:highest');
        if ($cached !== null) {
            $values[] = (int) $cached;
        }

        return $values === [] ? null : max($values);
    }

    private function captureUsage(Response $response, array $context): void
    {
        $appHeader = $response->header('X-App-Usage');
        if (is_string($appHeader) && $appHeader !== '') {
            $parsed = json_decode($appHeader, true);
            if (is_array($parsed)) {
                $this->storeSnapshot('app', 'app', 'platform', $parsed);
            }
        }

        $buc = $response->header('X-Business-Use-Case-Usage');
        if (is_string($buc) && $buc !== '') {
            $parsed = json_decode($buc, true);
            if (is_array($parsed)) {
                foreach ($parsed as $scopeKey => $entries) {
                    if (!is_array($entries)) {
                        continue;
                    }
                    foreach ($entries as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $family = (string) ($entry['type'] ?? 'whatsapp');
                        $this->storeSnapshot($family, 'waba', (string) $scopeKey, $entry);
                    }
                }
            }
        }

        $this->maybeUsageAlert($context);
    }

    private function storeSnapshot(string $family, string $scopeType, string $scopeKey, array $payload): void
    {
        $call = $this->percent($payload['call_count'] ?? null);
        $cpu = $this->percent($payload['total_cputime'] ?? null);
        $time = $this->percent($payload['total_time'] ?? null);
        $values = array_values(array_filter([$call, $cpu, $time], fn ($v) => $v !== null));
        $usage = $values === [] ? null : max($values);

        MetaApiUsageSnapshot::query()->updateOrCreate(
            ['family' => $family, 'scope_type' => $scopeType, 'scope_key' => $scopeKey],
            [
                'call_count' => $call,
                'total_cputime' => $cpu,
                'total_time' => $time,
                'usage_percent' => $usage,
                'estimated_time_to_regain' => isset($payload['estimated_time_to_regain_access']) ? (int) $payload['estimated_time_to_regain_access'] : null,
                'raw' => $payload,
                'recorded_at' => now(),
            ],
        );

        if ($usage !== null) {
            Cache::put($this->usageCacheKey($family, $scopeType === 'waba' ? $scopeKey : null), $usage, 300);
            Cache::put('meta:usage:highest', max((int) Cache::get('meta:usage:highest', 0), $usage), 300);
        }
        $regain = isset($payload['estimated_time_to_regain_access']) ? (int) $payload['estimated_time_to_regain_access'] : 0;
        if ($regain > 0) {
            Cache::put('meta:regain:' . ($scopeType === 'waba' ? $scopeKey : 'app'), time() + $regain, $regain + 5);
        }
    }

    private function maybeUsageAlert(array $context): void
    {
        $percent = MetaApiUsageSnapshot::query()->max('usage_percent');
        if ($percent === null) {
            return;
        }
        $status = $this->statusFor((int) $percent);
        if (!in_array($status, ['warning', 'critical', 'emergency'], true)) {
            return;
        }

        $severity = $status === 'warning' ? 'warning' : 'critical';
        $this->alert(
            $severity,
            'usage_' . $status,
            'Meta API usage is ' . $status,
            'Meta-reported usage reached ' . (int) $percent . '%. Internal threshold: ' . $status . '.',
            $context + ['family' => 'usage'],
        );
    }

    private function maybeRepeatedFailureAlert(array $context, string $message): void
    {
        $endpoint = $context['endpoint'] ?? 'unknown';
        $count = MetaApiRequest::query()
            ->where('endpoint', $endpoint)
            ->where('success', false)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->count();
        if ($count >= 5) {
            $this->alert('warning', 'repeated_endpoint_failure', 'Repeated Meta API failures', $endpoint . ': ' . $message, $context);
        }
    }

    private function storeRequest(array $context, array $values): void
    {
        $context = $this->attachConnection($context);

        MetaApiRequest::query()->create(array_merge([
            'business_id' => $context['business_id'] ?? null,
            'whatsapp_connection_id' => $context['connection_id'] ?? null,
            'waba_id' => $context['waba_id'] ?? null,
            'phone_number_id' => $context['phone_number_id'] ?? null,
            'method' => strtoupper((string) ($context['method'] ?? 'GET')),
            'endpoint' => (string) ($context['endpoint'] ?? 'unknown'),
            'family' => (string) ($context['family'] ?? 'app'),
            'priority' => (string) ($context['priority'] ?? 'standard'),
            'created_at' => now(),
        ], $values));
    }

    /**
     * Graph helpers often know the business and phone/WABA id without passing
     * the WhatsAppConnection model. Attach the matching connection so account
     * monitoring can show the same live traffic the overview already counts.
     */
    private function attachConnection(array $context): array
    {
        if (!empty($context['connection_id']) || empty($context['business_id'])) {
            return $context;
        }

        $query = WhatsAppConnection::withoutGlobalScopes()
            ->where('business_id', (int) $context['business_id']);

        if (!empty($context['phone_number_id'])) {
            $query->where('phone_number_id', $context['phone_number_id']);
        } elseif (!empty($context['waba_id'])) {
            $query->where('business_account_id', $context['waba_id']);
        }

        $connection = $query->latest('id')->first();
        if (!$connection) {
            return $context;
        }

        $context['connection_id'] = $connection->id;
        $context['waba_id'] = $context['waba_id'] ?? $connection->business_account_id;
        $context['phone_number_id'] = $context['phone_number_id'] ?? $connection->phone_number_id;

        return $context;
    }

    private function percent(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return max(0, min(100, (int) $value));
    }

    private function usageCacheKey(?string $family, ?string $wabaId): string
    {
        return 'meta:usage:' . ($family ?: 'any') . ':' . ($wabaId ?: 'app');
    }

    public function sanitize(string $message): string
    {
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;
        $message = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', $message) ?? $message;
        $message = preg_replace('/client_secret=[^&\s]+/i', 'client_secret=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 500);
    }

    private function safe(callable $callback): void
    {
        if (!$this->enabled() && !config('meta_api.protection_enabled')) {
            return;
        }

        try {
            $callback();
        } catch (Throwable $e) {
            Log::warning('Meta API monitoring failed without interrupting messaging.', [
                'error' => $this->sanitize($e->getMessage()),
            ]);
        }
    }
}
