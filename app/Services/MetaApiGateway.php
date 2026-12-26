<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Single exit point for Meta Graph calls. Adds pacing, usage-aware throttling,
 * duplicate GET suppression, header monitoring, and bounded retries for
 * idempotent reads. Message POSTs are never retried here.
 */
class MetaApiGateway
{
    public function __construct(private MetaApiMonitor $monitor)
    {
    }

    /**
     * @param  array{token?: string|null, query?: array, json?: array, timeout?: int}  $options
     */
    public function send(string $method, string $url, array $options, array $context): Response
    {
        $method = strtoupper($method);
        $context['method'] = $method;
        $protection = (bool) config('meta_api.protection_enabled', true);

        if ($protection) {
            $this->guardUsage($context);
            $this->pace($context);
            $this->preventDuplicate($method, $url, $context);
        }

        $maxAttempts = ($protection && ($context['idempotent'] ?? false))
            ? max(1, (int) config('meta_api.retry.max_attempts', 3))
            : 1;

        $lastException = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $started = hrtime(true);
            try {
                $pending = Http::acceptJson()->timeout((int) ($options['timeout'] ?? 20));
                if (!empty($options['token'])) {
                    $pending = $pending->withToken($options['token']);
                }

                $response = match ($method) {
                    'GET' => $pending->get($url, $options['query'] ?? []),
                    'POST' => $pending->post($url, $options['json'] ?? $options['query'] ?? []),
                    'DELETE' => $pending->delete($url, $options['query'] ?? []),
                    default => $pending->send($method, $url, $options),
                };

                $duration = (int) ((hrtime(true) - $started) / 1_000_000);

                if ($response->failed()) {
                    $error = $response->json('error') ?? [];
                    $code = (string) ($error['code'] ?? $response->status());
                    $message = (string) ($error['message'] ?? $response->body());
                    $rateLimited = $this->isRateLimited($response, (int) ($error['code'] ?? 0));
                    $this->monitor->recordFailure($context, $response, $duration, $attempt, $message, $code, $rateLimited);

                    if ($protection && $attempt < $maxAttempts && $this->shouldRetry($response, (int) ($error['code'] ?? 0))) {
                        $this->monitor->heartbeat('retry', true);
                        $this->monitor->heartbeat('backoff', true);
                        $this->sleepBackoff($attempt, $response->header('Retry-After'));
                        continue;
                    }

                    $response->throw();
                }

                $this->monitor->recordSuccess($context, $response, $duration, $attempt);
                if ($protection) {
                    $this->monitor->heartbeat('queue', true);
                    $this->releaseDuplicate($method, $url, $context);
                }

                return $response;
            } catch (RequestException $e) {
                $lastException = $e;
                $this->releaseDuplicate($method, $url, $context);
                throw $e;
            } catch (ConnectionException $e) {
                $duration = (int) ((hrtime(true) - $started) / 1_000_000);
                $this->monitor->recordFailure($context, null, $duration, $attempt, $e->getMessage());
                $lastException = $e;
                if ($protection && $attempt < $maxAttempts && ($context['idempotent'] ?? false)) {
                    $this->monitor->heartbeat('retry', true);
                    $this->monitor->heartbeat('backoff', true);
                    $this->sleepBackoff($attempt, null);
                    continue;
                }
                $this->releaseDuplicate($method, $url, $context);
                throw $e;
            } catch (Throwable $e) {
                $this->releaseDuplicate($method, $url, $context);
                throw $e;
            }
        }

        $this->releaseDuplicate($method, $url, $context);
        throw $lastException ?? new \RuntimeException('Meta API request failed.');
    }

    private function guardUsage(array $context): void
    {
        $percent = $this->monitor->latestUsagePercent($context['family'] ?? null, $context['waba_id'] ?? null);
        $regain = (int) Cache::get('meta:regain:' . ($context['waba_id'] ?? 'app'), 0);
        $priority = $context['priority'] ?? 'standard';
        $status = $this->monitor->statusFor($percent);

        if ($regain > time()) {
            $this->monitor->heartbeat('throttle', true);
            throw new WhatsAppApiException('Meta asked Crediping to wait before sending more requests.', 429, 429, max(1, $regain - time()));
        }

        if (in_array($status, ['critical', 'emergency'], true) && $priority === 'background') {
            $this->monitor->heartbeat('throttle', true);
            throw new WhatsAppApiException('Non-essential Meta requests are paused while usage is ' . $status . '.', 429, 429, 15);
        }

        if ($status === 'emergency' && $priority !== 'essential') {
            $this->monitor->heartbeat('throttle', true);
            throw new WhatsAppApiException('Meta API usage is at an emergency level; this request was deferred.', 429, 429, 20);
        }

        if (in_array($status, ['warning', 'critical'], true)) {
            $this->monitor->heartbeat('throttle', true);
        }
    }

    private function pace(array $context): void
    {
        if (!config('meta_api.pace.enabled') || app()->environment('testing')) {
            $this->monitor->heartbeat('queue', true);
            return;
        }

        $globalKey = 'meta-pace:global';
        $wabaKey = 'meta-pace:waba:' . ($context['waba_id'] ?? 'app') . ':biz:' . ($context['business_id'] ?? 'none');
        $maxWait = max(0, (int) config('meta_api.pace.max_wait_ms', 1500));
        $waited = 0;

        while (
            RateLimiter::tooManyAttempts($globalKey, (int) config('meta_api.pace.global_per_second', 20))
            || RateLimiter::tooManyAttempts($wabaKey, (int) config('meta_api.pace.waba_per_second', 8))
        ) {
            if ($waited >= $maxWait) {
                $this->monitor->heartbeat('queue', true);
                if (($context['priority'] ?? '') === 'essential') {
                    break;
                }
                throw new WhatsAppApiException('Meta API request queue is busy. The request was deferred.', 429, 429, 2);
            }
            usleep(50_000);
            $waited += 50;
        }

        RateLimiter::hit($globalKey, 1);
        RateLimiter::hit($wabaKey, 1);
        $this->monitor->heartbeat('queue', true);
    }

    private function preventDuplicate(string $method, string $url, array $context): void
    {
        if ($method !== 'GET') {
            return;
        }

        $key = $this->duplicateKey($method, $url, $context);
        if (!Cache::add($key, 1, 8)) {
            $this->monitor->heartbeat('dedupe', true);
            usleep(120_000);
        } else {
            $this->monitor->heartbeat('dedupe', true);
        }
    }

    private function releaseDuplicate(string $method, string $url, array $context): void
    {
        if ($method === 'GET') {
            Cache::forget($this->duplicateKey($method, $url, $context));
        }
    }

    private function duplicateKey(string $method, string $url, array $context): string
    {
        return 'meta:inflight:' . sha1($method . '|' . $url . '|' . ($context['business_id'] ?? 'none') . '|' . ($context['endpoint'] ?? ''));
    }

    private function shouldRetry(Response $response, int $code): bool
    {
        if ($this->isRateLimited($response, $code)) {
            return false;
        }

        return in_array($response->status(), [500, 502, 503, 504], true);
    }

    private function isRateLimited(Response $response, int $code): bool
    {
        return $response->status() === 429 || in_array($code, [4, 17, 32, 613, 80007, 130429, 131056], true);
    }

    private function sleepBackoff(int $attempt, mixed $retryAfter): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $base = (int) config('meta_api.retry.base_delay_ms', 250);
        $max = (int) config('meta_api.retry.max_delay_ms', 4000);
        $delay = min($max, $base * (2 ** ($attempt - 1)));
        if (is_numeric($retryAfter)) {
            $delay = min($max, max($delay, ((int) $retryAfter) * 1000));
        }
        usleep($delay * 1000);
    }
}
