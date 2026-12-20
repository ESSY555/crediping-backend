<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Customer;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppContactSyncRun;
use App\Models\WhatsAppSyncedContact;
use App\Services\WhatsAppOnboardingService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class WhatsAppContactSyncTest extends TestCase
{
    use RefreshDatabase, CreatesTenants;

    public function test_initial_synchronization_imports_five_thousand_contacts_in_batches(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->receiveContacts($connection, $this->contacts(1, 5000));

        $this->assertSame(5000, WhatsAppSyncedContact::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $run = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', [
            'select_all_eligible' => true,
        ])->assertStatus(202)->json('data');

        $this->assertSame('completed', $run['status']);
        $this->assertSame(5000, $run['imported_count']);
        $this->assertSame(5000, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, WhatsAppSyncedContact::withoutGlobalScopes()->where('business_id', $business->id)->where('import_status', 'pending')->count());
    }

    public function test_second_and_third_synchronizations_import_only_new_contacts(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->receiveContacts($connection, $this->contacts(1, 5));
        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202);
        $this->assertSame(5, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $this->receiveContacts($connection, $this->contacts(6, 8));
        $second = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(3, $second['imported_count']);
        $this->assertSame(8, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $this->receiveContacts($connection, $this->contacts(9, 10));
        $third = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(2, $third['imported_count']);
        $this->assertSame(10, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_repeated_synchronization_does_not_duplicate_customers_or_overwrite_names(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $existing = $this->customerFor($business, ['name' => 'Manual Name', 'phone' => '+2348010000001']);
        $this->receiveContacts($connection, [[
            'type' => 'contact',
            'action' => 'add',
            'contact' => ['full_name' => 'WhatsApp Name', 'phone_number' => '08010000001', 'user_id' => 'US.1'],
        ]]);

        $first = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(0, $first['imported_count']);
        $this->assertSame(1, $first['skipped_existing_count']);
        $this->assertSame('Manual Name', $existing->fresh()->name);

        $again = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(0, $again['imported_count']);
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_phone_normalization_missing_names_and_already_imported_contacts(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->customerFor($business, ['name' => 'Ada', 'phone' => '08012345678']);
        $this->receiveContacts($connection, [
            ['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'Ada WhatsApp', 'phone_number' => '+2348012345678', 'user_id' => 'US.ada']],
            ['type' => 'contact', 'action' => 'add', 'contact' => ['phone_number' => '2348099990000', 'user_id' => 'US.noname']],
            ['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'No Phone', 'user_id' => 'US.nophone']],
        ]);

        $list = $this->actingAs($user)->getJson('/api/v1/customers/whatsapp-contacts')->assertOk()->json('data.data');
        $byUser = collect($list)->keyBy('whatsapp_user_id');
        $this->assertTrue($byUser['US.ada']['already_exists']);
        $this->assertFalse($byUser['US.ada']['eligible']);
        $this->assertSame('2348099990000', $byUser['US.noname']['name']);
        $this->assertTrue($byUser['US.noname']['eligible']);
        $this->assertTrue($byUser['US.nophone']['eligible']);

        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202);
        $this->assertSame(3, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertDatabaseHas('customers', ['business_id' => $business->id, 'phone_normalized' => '2348012345678', 'name' => 'Ada']);
        $this->assertDatabaseHas('customers', ['business_id' => $business->id, 'name' => '2348099990000']);

        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.imported_count', 0);
        $this->assertSame(3, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_previously_excluded_contacts_are_not_imported_silently(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->receiveContacts($connection, $this->contacts(1, 2));
        $ids = WhatsAppSyncedContact::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->pluck('id');

        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/exclude', ['contact_ids' => [$ids[0]]])->assertOk();
        $run = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');

        $this->assertSame(1, $run['imported_count']);
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame('excluded', WhatsAppSyncedContact::withoutGlobalScopes()->find($ids[0])->import_status);

        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['contact_ids' => [$ids[0]]])->assertStatus(202);
        $this->assertSame(2, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_failed_batch_can_be_retried_without_losing_completed_contacts(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->receiveContacts($connection, $this->contacts(1, 2));

        $calls = 0;
        Customer::creating(function () use (&$calls) {
            $calls++;
            if ($calls === 2) {
                throw new \RuntimeException('Temporary customer write failure');
            }
        });

        $run = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame('completed_with_failures', $run['status']);
        $this->assertSame(1, $run['imported_count']);
        $this->assertSame(1, $run['failed_count']);
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $retried = $this->actingAs($user)->postJson("/api/v1/customers/whatsapp-contacts/runs/{$run['id']}/retry")->assertOk()->json('data');
        $this->assertSame('completed', $retried['status']);
        $this->assertSame(2, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_two_businesses_synchronize_independently_and_concurrent_jobs_are_blocked(): void
    {
        [$userA, $businessA, $connectionA] = $this->coexistenceBusiness('Alpha', 'phone-a');
        [$userB, $businessB, $connectionB] = $this->coexistenceBusiness('Beta', 'phone-b');
        $this->receiveContacts($connectionA, $this->contacts(1, 2, 'US.a'));
        $this->receiveContacts($connectionB, $this->contacts(1, 3, 'US.b'));

        $this->actingAs($userA)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202);
        $this->actingAs($userB)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202);

        $this->assertSame(2, Customer::withoutGlobalScopes()->where('business_id', $businessA->id)->count());
        $this->assertSame(3, Customer::withoutGlobalScopes()->where('business_id', $businessB->id)->count());
        $this->actingAs($userA)->getJson('/api/v1/customers/whatsapp-contacts')->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($userB)->getJson('/api/v1/customers/whatsapp-contacts/runs')->assertOk()->assertJsonPath('data.total', 1);

        Queue::fake();
        $this->asTenant($businessA->id, fn () => WhatsAppContactSyncRun::create([
            'whatsapp_connection_id' => $connectionA->id,
            'status' => 'processing',
            'started_at' => now(),
        ]));
        $this->actingAs($userA)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sync');
        Queue::assertNothingPushed();
    }

    public function test_cloud_api_connections_cannot_use_contact_synchronization(): void
    {
        [$user, $business] = $this->membership();
        $this->connectionFor($business, 'phone-cloud');

        $this->actingAs($user)->getJson('/api/v1/customers/whatsapp-contacts/status')
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.state', 'cloud_api_only');
        $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('connection');
    }

    public function test_legacy_local_phone_without_normalized_value_is_not_duplicated(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $existing = $this->customerFor($business, ['name' => 'Legacy Ada', 'phone' => '08012345678']);
        \Illuminate\Support\Facades\DB::table('customers')->where('id', $existing->id)->update([
            'phone' => '08012345678',
            'phone_normalized' => null,
        ]);

        $this->receiveContacts($connection, [[
            'type' => 'contact',
            'action' => 'add',
            'contact' => ['full_name' => 'Ada WhatsApp', 'phone_number' => '+2348012345678', 'user_id' => 'US.legacy'],
        ]]);

        $run = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(0, $run['imported_count']);
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame('Legacy Ada', $existing->fresh()->name);
    }

    public function test_stuck_queued_contacts_from_a_failed_run_can_be_imported_later(): void
    {
        [$user, $business, $connection] = $this->coexistenceBusiness();
        $this->receiveContacts($connection, $this->contacts(1, 2));
        $contact = WhatsAppSyncedContact::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->first();

        $run = $this->asTenant($business->id, fn () => WhatsAppContactSyncRun::create([
            'whatsapp_connection_id' => $connection->id,
            'status' => WhatsAppContactSyncRun::STATUS_FAILED,
            'started_at' => now(),
            'completed_at' => now(),
        ]));

        $this->asTenant($business->id, fn () => $contact->update([
            'import_status' => WhatsAppSyncedContact::STATUS_QUEUED,
            'import_run_id' => $run->id,
        ]));

        $imported = $this->actingAs($user)->postJson('/api/v1/customers/whatsapp-contacts/import', ['select_all_eligible' => true])->assertStatus(202)->json('data');
        $this->assertSame(2, $imported['imported_count']);
        $this->assertSame(2, Customer::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_csv_import_still_works_alongside_whatsapp_contact_sync(): void
    {
        [$user] = $this->membership();
        $csv = "name,phone\nCSV Customer,+2348030000099\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('customers.csv', $csv);

        $this->actingAs($user)->post('/api/v1/customers/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1);
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Business, 2: WhatsAppConnection} */
    private function coexistenceBusiness(string $name = 'Acme', string $phoneId = 'phone-coex'): array
    {
        [$user, $business] = $this->membership($name);
        $connection = $this->connectionFor($business, $phoneId);
        $this->asTenant($business->id, fn () => $connection->update([
            'onboarding_flow' => WhatsAppConnection::FLOW_COEXISTENCE,
            'is_on_biz_app' => true,
            'contacts_sync_requested_at' => now(),
            'display_phone_number' => '2348012345678',
        ]));

        return [$user, $business, $connection->fresh()];
    }

    private function receiveContacts(WhatsAppConnection $connection, array $items): void
    {
        (new ProcessWhatsAppWebhook([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $connection->business_account_id,
                'changes' => [[
                    'field' => 'smb_app_state_sync',
                    'value' => [
                        'metadata' => ['phone_number_id' => $connection->phone_number_id],
                        'state_sync' => $items,
                    ],
                ]],
            ]],
        ]))->handle(app(WhatsAppService::class), app(WhatsAppOnboardingService::class));
    }

    /** @return list<array<string, mixed>> */
    private function contacts(int $from, int $to, string $prefix = 'US'): array
    {
        $items = [];
        for ($i = $from; $i <= $to; $i++) {
            $items[] = [
                'type' => 'contact',
                'action' => 'add',
                'contact' => [
                    'full_name' => "Contact {$i}",
                    'phone_number' => '23480' . str_pad((string) $i, 8, '0', STR_PAD_LEFT),
                    'user_id' => "{$prefix}.{$i}",
                ],
            ];
        }

        return $items;
    }
}
