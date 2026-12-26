<?php

namespace Tests\Feature\Api\V1;

use App\Models\MetaApiAlert;
use App\Models\MetaApiRequest;
use App\Models\MetaApiUsageSnapshot;
use App\Models\User;
use App\Services\MetaApiCache;
use App\Services\MetaApiGateway;
use App\Services\MetaApiMonitor;
use App\Services\WhatsAppCloudApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class MetaApiMonitoringTest extends TestCase
{
    use RefreshDatabase, CreatesTenants;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_graph_calls_record_usage_headers_and_request_rows(): void
    {
        [$user, $business] = $this->membership();
        $connection = $this->connectionFor($business);

        Http::fake([
            'graph.facebook.com/*' => Http::response(
                ['id' => 'phone-1', 'display_phone_number' => '2348000000000'],
                200,
                [
                    'X-App-Usage' => json_encode(['call_count' => 72, 'total_cputime' => 10, 'total_time' => 12]),
                    'X-Business-Use-Case-Usage' => json_encode([
                        'waba-phone-1' => [[
                            'type' => 'whatsapp',
                            'call_count' => 40,
                            'total_cputime' => 8,
                            'total_time' => 9,
                            'estimated_time_to_regain_access' => 0,
                        ]],
                    ]),
                ],
            ),
        ]);

        $this->asTenant($business->id, fn () => app(WhatsAppCloudApi::class)->phoneNumber('secret-token', 'phone-1'));

        $this->assertDatabaseHas('meta_api_requests', [
            'business_id' => $business->id,
            'endpoint' => 'phone.get',
            'success' => 1,
        ]);
        $this->assertSame(72, MetaApiUsageSnapshot::query()->where('scope_type', 'app')->value('usage_percent'));
        $this->assertSame('warning', app(MetaApiMonitor::class)->statusFor(72));
        $this->assertTrue(MetaApiAlert::query()->where('type', 'usage_warning')->exists());
        $this->assertNotNull($connection->id);
        $this->assertNotNull($user->id);
        $this->assertDatabaseHas('meta_api_requests', [
            'endpoint' => 'phone.get',
            'whatsapp_connection_id' => $connection->id,
            'waba_id' => $connection->business_account_id,
        ]);

        $admin = $this->superAdmin();
        $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/accounts')
            ->assertOk()
            ->assertJsonPath('data.0.total', 1)
            ->assertJsonPath('data.0.successful', 1);
    }

    public function test_phone_number_reads_are_cached_per_business(): void
    {
        [, $businessA] = $this->membership('Alpha');
        [, $businessB] = $this->membership('Beta');

        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['id' => 'phone-a', 'verified_name' => 'Alpha'])
                ->push(['id' => 'phone-b', 'verified_name' => 'Beta']),
        ]);

        $api = app(WhatsAppCloudApi::class);
        $this->asTenant($businessA->id, fn () => $api->phoneNumber('token-a', 'phone-a'));
        $this->asTenant($businessA->id, fn () => $api->phoneNumber('token-a', 'phone-a'));
        $this->asTenant($businessB->id, fn () => $api->phoneNumber('token-b', 'phone-b'));

        Http::assertSentCount(2);
        $this->assertSame('Alpha', app(MetaApiCache::class)->get(app(MetaApiCache::class)->phoneKey($businessA->id, 'phone-a'))['verified_name']);
        $this->assertSame('Beta', app(MetaApiCache::class)->get(app(MetaApiCache::class)->phoneKey($businessB->id, 'phone-b'))['verified_name']);
        $this->assertNull(app(MetaApiCache::class)->get(app(MetaApiCache::class)->phoneKey($businessA->id, 'phone-b')));
    }

    public function test_rate_limit_responses_are_recorded_and_not_retried_in_a_loop(): void
    {
        [, $business] = $this->membership();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Rate limit hit', 'code' => 80007]], 429, ['Retry-After' => '12']),
        ]);

        try {
            $this->asTenant($business->id, fn () => app(WhatsAppCloudApi::class)->phoneNumber('token', 'phone-1'));
            $this->fail('Expected a WhatsApp API exception.');
        } catch (\App\Services\WhatsAppApiException $e) {
            $this->assertSame(429, $e->httpStatus);
        }

        Http::assertSentCount(1);
        $this->assertDatabaseHas('meta_api_requests', [
            'endpoint' => 'phone.get',
            'rate_limited' => 1,
            'success' => 0,
        ]);
    }

    public function test_idempotent_reads_retry_server_errors_with_a_limit(): void
    {
        config(['meta_api.retry.max_attempts' => 3]);
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'temporary', 'code' => 2]], 500)
                ->push(['id' => 'phone-1'], 200),
        ]);

        $response = app(MetaApiGateway::class)->send('GET', 'https://graph.facebook.com/v22.0/phone-1', [
            'token' => 'token',
        ], [
            'endpoint' => 'phone.get',
            'family' => 'whatsapp_business_management',
            'priority' => 'standard',
            'idempotent' => true,
        ]);

        $this->assertTrue($response->successful());
        Http::assertSentCount(2);
        $this->assertSame(2, MetaApiRequest::query()->count());
    }

    public function test_gateway_throttle_exception_is_autoloadable_without_cloud_api(): void
    {
        MetaApiUsageSnapshot::query()->create([
            'family' => 'app',
            'scope_type' => 'app',
            'scope_key' => 'platform',
            'usage_percent' => 90,
            'recorded_at' => now(),
        ]);

        $this->expectException(\App\Services\WhatsAppApiException::class);
        app(MetaApiGateway::class)->send('GET', 'https://graph.facebook.com/v22.0/waba/message_templates', [
            'token' => 'token',
        ], [
            'endpoint' => 'templates.list',
            'family' => 'whatsapp_business_management',
            'priority' => 'background',
            'idempotent' => true,
        ]);
    }

    public function test_background_reads_are_deferred_at_critical_usage(): void
    {
        MetaApiUsageSnapshot::query()->create([
            'family' => 'app',
            'scope_type' => 'app',
            'scope_key' => 'platform',
            'usage_percent' => 90,
            'recorded_at' => now(),
        ]);
        Cache::put('meta:usage:whatsapp_business_management:app', 90, 300);

        Http::fake(['graph.facebook.com/*' => Http::response(['data' => []], 200)]);

        $this->expectException(\App\Services\WhatsAppApiException::class);
        app(MetaApiGateway::class)->send('GET', 'https://graph.facebook.com/v22.0/waba/message_templates', [
            'token' => 'token',
        ], [
            'endpoint' => 'templates.list',
            'family' => 'whatsapp_business_management',
            'priority' => 'background',
            'idempotent' => true,
        ]);
    }

    public function test_admin_monitoring_endpoints_require_console_admin_and_hide_secrets(): void
    {
        [$owner, $business] = $this->membership();
        $this->connectionFor($business);
        MetaApiRequest::query()->create([
            'business_id' => $business->id,
            'method' => 'GET',
            'endpoint' => 'phone.get',
            'family' => 'whatsapp_business_management',
            'success' => false,
            'error_message' => 'token access_token=SECRETVALUE failed',
            'created_at' => now(),
        ]);

        $this->actingAs($owner)->getJson('/api/v1/admin/api-monitoring')->assertForbidden();

        $admin = $this->superAdmin();
        $overview = $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring')->assertOk();
        $overview->assertJsonPath('data.cards.total_calls.value', 1);
        $this->assertStringNotContainsString('SECRETVALUE', $overview->getContent());

        $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/charts')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/endpoints')->assertOk()->assertJsonPath('data.0.endpoint', 'phone.get');
        $accounts = $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/accounts')->assertOk();
        $this->assertStringNotContainsString('secret-token', $accounts->getContent());
        $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/errors?endpoint=phone.get')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/admin/api-monitoring/alerts?type=usage_warning')->assertOk();

        $alert = MetaApiAlert::query()->create([
            'severity' => 'warning',
            'type' => 'usage_warning',
            'title' => 'Usage warning',
            'description' => 'Test',
            'status' => 'open',
            'fingerprint' => 'abc',
        ]);
        $this->actingAs($admin)->postJson("/api/v1/admin/api-monitoring/alerts/{$alert->id}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged');
    }

    public function test_business_users_cannot_acknowledge_monitoring_alerts(): void
    {
        [$owner] = $this->membership();
        $alert = MetaApiAlert::query()->create([
            'severity' => 'warning',
            'type' => 'usage_warning',
            'title' => 'Usage warning',
            'description' => 'Test',
            'status' => 'open',
            'fingerprint' => 'def',
        ]);

        $this->actingAs($owner)->postJson("/api/v1/admin/api-monitoring/alerts/{$alert->id}/acknowledge")->assertForbidden();
        $this->assertSame('open', $alert->fresh()->status);
        $this->assertInstanceOf(User::class, $owner);
    }
}
