<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Models\MetaApiAlert;
use App\Models\MetaApiHeartbeat;
use App\Models\MetaApiRequest;
use App\Models\MetaApiUsageSnapshot;
use App\Models\WhatsAppConnection;
use App\Services\MetaApiMonitor;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ApiMonitoringController extends ApiController
{
    public function __construct(private MetaApiMonitor $monitor)
    {
    }

    public function overview(Request $request)
    {
        [$from, $to] = $this->range($request);
        $usage = $this->monitor->currentUsage();
        $percent = $usage['highest_percent'];

        $totals = MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when success = 1 then 1 else 0 end) as successful')
            ->selectRaw('sum(case when success = 0 then 1 else 0 end) as failed')
            ->selectRaw('sum(case when rate_limited = 1 then 1 else 0 end) as rate_limited')
            ->selectRaw('avg(duration_ms) as avg_duration')
            ->first();

        $previousFrom = $from->copy()->subSeconds($from->diffInSeconds($to) ?: 1);
        $previousTotal = MetaApiRequest::query()->whereBetween('created_at', [$previousFrom, $from])->count();
        $currentTotal = (int) ($totals->total ?? 0);

        return $this->successResponse('API monitoring overview retrieved successfully.', [
            'generated_at' => now()->toIso8601String(),
            'refresh_seconds' => (int) config('meta_api.dashboard_refresh_seconds', 30),
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'protection_enabled' => (bool) config('meta_api.protection_enabled'),
            'monitoring_enabled' => (bool) config('meta_api.monitoring_enabled'),
            'thresholds' => config('meta_api.thresholds'),
            'cards' => [
                'current_usage' => [
                    'value' => $percent,
                    'unit' => 'percent',
                    'source' => $percent === null ? 'not_yet_collected' : 'meta_headers',
                    'status' => $usage['status'],
                    'label' => 'Current Meta API usage',
                ],
                'remaining_capacity' => [
                    'value' => $percent === null ? null : max(0, 100 - $percent),
                    'unit' => 'percent',
                    'source' => $percent === null ? 'not_yet_collected' : 'derived_from_meta_headers',
                    'note' => 'Derived from Meta-reported usage headers. This is not an official Meta quota figure.',
                    'status' => $usage['status'],
                    'label' => 'Remaining API capacity',
                ],
                'total_calls' => [
                    'value' => $currentTotal,
                    'source' => 'historical',
                    'trend' => $this->trend($currentTotal, $previousTotal),
                    'label' => 'Total API calls',
                ],
                'successful' => [
                    'value' => (int) ($totals->successful ?? 0),
                    'source' => 'historical',
                    'label' => 'Successful API requests',
                ],
                'failed' => [
                    'value' => (int) ($totals->failed ?? 0),
                    'source' => 'historical',
                    'label' => 'Failed API requests',
                ],
                'rate_limit_errors' => [
                    'value' => (int) ($totals->rate_limited ?? 0),
                    'source' => 'historical',
                    'label' => 'Rate limit errors',
                ],
                'connected_accounts' => [
                    'value' => WhatsAppConnection::withoutGlobalScopes()->where('status', '!=', 'disconnected')->count(),
                    'source' => 'live',
                    'label' => 'Connected WhatsApp Business accounts',
                ],
                'avg_response_time_ms' => [
                    'value' => $totals->avg_duration !== null ? (int) round((float) $totals->avg_duration) : null,
                    'source' => $totals->avg_duration === null ? 'not_yet_collected' : 'historical',
                    'label' => 'Average API response time',
                ],
            ],
            'usage' => [
                'status' => $usage['status'],
                'highest_percent' => $percent,
                'app' => $this->presentSnapshot($usage['app']),
                'accounts' => $usage['snapshots']->where('scope_type', 'waba')->values()->map(fn ($row) => $this->presentSnapshot($row)),
            ],
            'hourly' => $this->bucketed($from, $to, 'hour'),
            'daily' => $this->bucketed($from->copy()->min(now()->subDays(29)), $to, 'day'),
            'protection' => $this->protectionStatus(),
        ]);
    }

    public function charts(Request $request)
    {
        [$from, $to] = $this->range($request);
        $interval = $from->diffInHours($to) <= 48 ? 'hour' : 'day';

        $series = $this->bucketed($from, $to, $interval);
        $endpoints = MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('endpoint, count(*) as total, avg(duration_ms) as avg_duration')
            ->groupBy('endpoint')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return $this->successResponse('API monitoring charts retrieved successfully.', [
            'interval' => $interval,
            'series' => $series,
            'top_endpoints' => $endpoints,
            'empty' => $series === [],
        ]);
    }

    public function endpoints(Request $request)
    {
        [$from, $to] = $this->range($request);
        $sort = in_array($request->query('sort'), ['total', 'failed', 'avg_duration', 'last_request'], true)
            ? $request->query('sort')
            : 'total';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $query = MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('endpoint')
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when success = 1 then 1 else 0 end) as successful')
            ->selectRaw('sum(case when success = 0 then 1 else 0 end) as failed')
            ->selectRaw('avg(duration_ms) as avg_duration')
            ->selectRaw('max(created_at) as last_request')
            ->groupBy('endpoint');

        if ($search = trim((string) $request->query('search'))) {
            $query->where('endpoint', 'like', '%' . $search . '%');
        }
        if ($family = $request->query('family')) {
            $query->where('family', $family);
        }

        $rows = $query->orderBy($sort === 'last_request' ? 'last_request' : $sort, $direction)->get()
            ->map(function ($row) {
                $failed = (int) $row->failed;
                $total = (int) $row->total;

                return [
                    'endpoint' => $row->endpoint,
                    'total' => $total,
                    'successful' => (int) $row->successful,
                    'failed' => $failed,
                    'avg_duration_ms' => $row->avg_duration !== null ? (int) round((float) $row->avg_duration) : null,
                    'last_request' => $row->last_request ? Carbon::parse($row->last_request)->toIso8601String() : null,
                    'status' => $failed === 0 ? 'healthy' : ($failed / max(1, $total) >= 0.5 ? 'error' : 'degraded'),
                ];
            });

        return $this->successResponse('API endpoint activity retrieved successfully.', $rows);
    }

    public function accounts(Request $request)
    {
        [$from, $to] = $this->range($request);
        $connections = WhatsAppConnection::withoutGlobalScopes()
            ->with('business:id,name,slug,status')
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest('id')
            ->get();

        $stats = MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('whatsapp_connection_id')
            ->selectRaw('whatsapp_connection_id')
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when success = 1 then 1 else 0 end) as successful')
            ->selectRaw('sum(case when success = 0 then 1 else 0 end) as failed')
            ->selectRaw('max(case when success = 1 then created_at else null end) as last_success_at')
            ->groupBy('whatsapp_connection_id')
            ->get()
            ->keyBy('whatsapp_connection_id');

        $unattributed = MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereNull('whatsapp_connection_id')
            ->whereNotNull('business_id')
            ->selectRaw('business_id')
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when success = 1 then 1 else 0 end) as successful')
            ->selectRaw('sum(case when success = 0 then 1 else 0 end) as failed')
            ->selectRaw('max(case when success = 1 then created_at else null end) as last_success_at')
            ->groupBy('business_id')
            ->get()
            ->keyBy('business_id');

        $connectionCounts = $connections->countBy('business_id');
        $usage = MetaApiUsageSnapshot::query()->where('scope_type', 'waba')->get()->groupBy('scope_key');

        $rows = $connections->map(function (WhatsAppConnection $connection) use ($stats, $unattributed, $connectionCounts, $usage) {
            $row = $stats->get($connection->id);
            $legacy = ($connectionCounts[$connection->business_id] ?? 0) === 1
                ? $unattributed->get($connection->business_id)
                : null;
            if ($legacy) {
                $row = (object) [
                    'total' => (int) ($row?->total ?? 0) + (int) $legacy->total,
                    'successful' => (int) ($row?->successful ?? 0) + (int) $legacy->successful,
                    'failed' => (int) ($row?->failed ?? 0) + (int) $legacy->failed,
                    'last_success_at' => collect([$row?->last_success_at, $legacy->last_success_at ?? null])->filter()->max(),
                ];
            }
            $recentError = MetaApiRequest::query()
                ->where(function ($query) use ($connection) {
                    $query->where('whatsapp_connection_id', $connection->id)
                        ->orWhere(function ($inner) use ($connection) {
                            $inner->whereNull('whatsapp_connection_id')
                                ->where('business_id', $connection->business_id);
                        });
                })
                ->where('success', false)
                ->latest('created_at')
                ->first(['error_message', 'error_code', 'created_at', 'endpoint']);

            return [
                'id' => $connection->id,
                'business_id' => $connection->business_id,
                'business_name' => $connection->business?->name,
                'waba_id' => $connection->business_account_id,
                'phone_number' => $this->maskPhone($connection->display_phone_number ?: $connection->phone_number_id),
                'status' => $connection->status,
                'total' => (int) ($row->total ?? 0),
                'successful' => (int) ($row->successful ?? 0),
                'failed' => (int) ($row->failed ?? 0),
                'last_success_at' => !empty($row?->last_success_at) ? Carbon::parse($row->last_success_at)->toIso8601String() : null,
                'recent_error' => $recentError,
                'usage' => ($usage->get($connection->business_account_id) ?? collect())->map(fn ($snap) => $this->presentSnapshot($snap))->values(),
            ];
        });

        return $this->successResponse('WhatsApp account API activity retrieved successfully.', $rows);
    }

    public function errors(Request $request)
    {
        [$from, $to] = $this->range($request);
        $query = MetaApiRequest::query()
            ->with(['business:id,name', 'connection:id,business_account_id,display_phone_number,phone_number_id'])
            ->where('success', false)
            ->whereBetween('created_at', [$from, $to]);

        if ($endpoint = $request->query('endpoint')) {
            $query->where('endpoint', $endpoint);
        }
        if ($businessId = $request->query('business_id')) {
            $query->where('business_id', (int) $businessId);
        }
        if ($request->query('rate_limited') === '1') {
            $query->where('rate_limited', true);
        }
        if ($recovery = $request->query('recovery_status')) {
            $query->where('recovery_status', $recovery);
        }
        if ($type = $request->query('error_type')) {
            if ($type === 'rate_limit') {
                $query->where('rate_limited', true);
            } elseif ($type === 'auth') {
                $query->whereIn('http_status', [401, 403]);
            }
        }

        $page = $query->latest('created_at')->paginate(min((int) $request->query('per_page', 25), 100));
        $page->getCollection()->transform(function (MetaApiRequest $row) {
            return [
                'id' => $row->id,
                'error_message' => $row->error_message,
                'error_code' => $row->error_code,
                'endpoint' => $row->endpoint,
                'business' => $row->business?->only(['id', 'name']),
                'waba_id' => $row->waba_id,
                'created_at' => $row->created_at,
                'attempt' => $row->attempt,
                'recovery_status' => $row->recovery_status,
                'rate_limited' => $row->rate_limited,
                'http_status' => $row->http_status,
            ];
        });

        return $this->successResponse('API error logs retrieved successfully.', $page);
    }

    public function alerts(Request $request)
    {
        $query = MetaApiAlert::query()->with(['business:id,name']);
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($severity = $request->query('severity')) {
            $query->where('severity', $severity);
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($endpoint = $request->query('endpoint')) {
            $query->where('endpoint', $endpoint);
        }
        if ($businessId = $request->query('business_id')) {
            $query->where('business_id', (int) $businessId);
        }

        return $this->successResponse(
            'API alerts retrieved successfully.',
            $query->latest()->paginate(min((int) $request->query('per_page', 25), 100)),
        );
    }

    public function acknowledge(Request $request, int $alert)
    {
        $alert = MetaApiAlert::query()->findOrFail($alert);
        $alert->update([
            'status' => 'acknowledged',
            'acknowledged_at' => now(),
            'acknowledged_by' => $request->user()->id,
        ]);

        return $this->successResponse('Alert acknowledged.', $alert->fresh());
    }

    private function range(Request $request): array
    {
        $preset = $request->query('range', '24h');
        $to = $request->filled('to') ? Carbon::parse($request->query('to'))->endOfDay() : now();
        $from = match ($preset) {
            '7d' => $to->copy()->subDays(7),
            '30d' => $to->copy()->subDays(30),
            'custom' => $request->filled('from') ? Carbon::parse($request->query('from'))->startOfDay() : $to->copy()->subDay(),
            default => $to->copy()->subDay(),
        };

        if ($request->filled('from') && $preset === 'custom') {
            $from = Carbon::parse($request->query('from'))->startOfDay();
        }

        return [$from, $to];
    }

    private function bucketed(Carbon $from, Carbon $to, string $interval): array
    {
        $driver = DB::connection()->getDriverName();
        $format = $interval === 'hour'
            ? ($driver === 'sqlite' ? "strftime('%Y-%m-%d %H:00:00', created_at)" : "DATE_FORMAT(created_at, '%Y-%m-%d %H:00:00')")
            : ($driver === 'sqlite' ? "strftime('%Y-%m-%d', created_at)" : 'DATE(created_at)');

        return MetaApiRequest::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("{$format} as bucket")
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when success = 1 then 1 else 0 end) as successful')
            ->selectRaw('sum(case when success = 0 then 1 else 0 end) as failed')
            ->selectRaw('sum(case when rate_limited = 1 then 1 else 0 end) as rate_limited')
            ->selectRaw('avg(duration_ms) as avg_duration')
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->map(fn ($row) => [
                'bucket' => $row->bucket,
                'total' => (int) $row->total,
                'successful' => (int) $row->successful,
                'failed' => (int) $row->failed,
                'rate_limited' => (int) $row->rate_limited,
                'avg_duration_ms' => $row->avg_duration !== null ? (int) round((float) $row->avg_duration) : null,
            ])
            ->all();
    }

    private function protectionStatus(): array
    {
        $components = [
            'queue' => 'API request queue',
            'throttle' => 'Request throttling',
            'cache' => 'Caching',
            'retry' => 'Automatic retry',
            'backoff' => 'Exponential backoff',
            'dedupe' => 'Duplicate request prevention',
            'webhook' => 'Webhook processing',
            'monitoring' => 'Background monitoring',
        ];

        $beats = MetaApiHeartbeat::query()->get()->keyBy('component');
        $protection = (bool) config('meta_api.protection_enabled');
        $monitoring = (bool) config('meta_api.monitoring_enabled');

        $rows = [];
        foreach ($components as $key => $label) {
            $beat = $beats->get($key);
            $configured = $key === 'monitoring' || $key === 'webhook' ? $monitoring || $key === 'webhook' : $protection;
            if ($key === 'webhook') {
                $configured = (bool) config('services.whatsapp.verify_token') || (bool) config('services.whatsapp.app_secret');
            }

            $status = 'not_configured';
            if ($configured) {
                if (!$beat) {
                    $status = 'inactive';
                } elseif ($beat->last_failure_at && (!$beat->last_success_at || $beat->last_failure_at->gt($beat->last_success_at))) {
                    $status = 'error';
                } elseif ($beat->last_success_at && $beat->last_success_at->lt(now()->subDay())) {
                    $status = 'degraded';
                } elseif ($beat->last_success_at) {
                    $status = 'active';
                } else {
                    $status = 'inactive';
                }
            }

            $rows[] = [
                'component' => $key,
                'label' => $label,
                'status' => $status,
                'last_success_at' => $beat?->last_success_at,
                'last_failure_at' => $beat?->last_failure_at,
                'last_error' => $beat?->last_error,
            ];
        }

        return $rows;
    }

    private function presentSnapshot(?MetaApiUsageSnapshot $row): ?array
    {
        if (!$row) {
            return null;
        }

        return [
            'family' => $row->family,
            'scope_type' => $row->scope_type,
            'scope_key' => $row->scope_key,
            'call_count' => $row->call_count,
            'total_cputime' => $row->total_cputime,
            'total_time' => $row->total_time,
            'usage_percent' => $row->usage_percent,
            'estimated_time_to_regain' => $row->estimated_time_to_regain,
            'recorded_at' => $row->recorded_at,
            'status' => $this->monitor->statusFor($row->usage_percent),
            'source' => 'meta_headers',
        ];
    }

    private function trend(int $current, int $previous): ?array
    {
        if ($previous === 0 && $current === 0) {
            return null;
        }

        return [
            'previous' => $previous,
            'delta' => $current - $previous,
        ];
    }

    private function maskPhone(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $value) ?: $value;
        if (strlen($digits) <= 4) {
            return str_repeat('•', strlen($digits));
        }

        return str_repeat('•', max(0, strlen($digits) - 4)) . substr($digits, -4);
    }
}
