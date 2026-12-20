<?php

namespace App\Services;

use App\Jobs\ImportWhatsAppContacts;
use App\Models\Customer;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppContactSyncRun;
use App\Models\WhatsAppSyncedContact;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores Meta coexistence contact webhooks and imports selected contacts
 * into the current business. This never re-requests Meta's one-time
 * smb_app_data contacts sync.
 */
class WhatsAppContactSyncService
{
    public const BATCH_SIZE = 100;

    public function storeFromWebhook(WhatsAppConnection $connection, array $value): void
    {
        $items = [];
        foreach (data_get($value, 'state_sync', []) as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'contact') {
                $items[] = $item;
            }
        }

        foreach (array_chunk($items, 200) as $chunk) {
            $this->upsertContactChunk($connection, $chunk);
        }
    }

    public function status(): array
    {
        $connection = $this->activeConnection();
        $run = WhatsAppContactSyncRun::query()->latest('id')->first();
        $lastSuccess = WhatsAppContactSyncRun::query()
            ->whereIn('status', [WhatsAppContactSyncRun::STATUS_COMPLETED, WhatsAppContactSyncRun::STATUS_COMPLETED_WITH_FAILURES])
            ->latest('completed_at')
            ->first();

        $counts = [
            'received' => WhatsAppSyncedContact::query()->count(),
            'eligible' => $this->eligibleQuery()->count(),
            'imported' => WhatsAppSyncedContact::query()->where('import_status', WhatsAppSyncedContact::STATUS_IMPORTED)->count(),
            'excluded' => WhatsAppSyncedContact::query()->where('import_status', WhatsAppSyncedContact::STATUS_EXCLUDED)->count(),
            'existing' => WhatsAppSyncedContact::query()->whereNotNull('customer_id')->where('import_status', '!=', WhatsAppSyncedContact::STATUS_IMPORTED)->count(),
            'ineligible' => WhatsAppSyncedContact::query()->where('import_status', WhatsAppSyncedContact::STATUS_INELIGIBLE)->count(),
        ];

        return [
            'available' => (bool) $connection?->isCoexistence(),
            'connection' => $connection ? [
                'id' => $connection->id,
                'status' => $connection->status,
                'onboarding_flow' => $connection->onboarding_flow,
                'is_on_biz_app' => (bool) $connection->is_on_biz_app,
                'contacts_sync_requested_at' => $connection->contacts_sync_requested_at,
                'contacts_synced_at' => $connection->contacts_synced_at,
            ] : null,
            'state' => $this->stateFor($connection, $run, $counts),
            'counts' => $counts,
            'current_run' => $run,
            'last_successful_sync_at' => $lastSuccess?->completed_at,
        ];
    }

    public function listContacts(array $filters = [])
    {
        $this->requireCoexistenceConnection();

        return WhatsAppSyncedContact::query()
            ->with('customer:id,name,phone')
            ->when(($filters['search'] ?? '') !== '', function ($query) use ($filters) {
                $search = $filters['search'];
                $query->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('phone_normalized', 'like', "%{$search}%");
                });
            })
            ->when(!empty($filters['eligible_only']), fn ($query) => $this->constrainEligible($query))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(min((int) ($filters['per_page'] ?? 50), 100));
    }

    public function presentContact(WhatsAppSyncedContact $contact): array
    {
        $existing = $contact->customer_id
            ? $contact->customer
            : $this->findExistingCustomer($contact);

        return [
            'id' => $contact->id,
            'name' => $contact->displayName(),
            'phone' => $contact->phone,
            'phone_normalized' => $contact->phone_normalized,
            'whatsapp_user_id' => $contact->whatsapp_user_id,
            'already_exists' => (bool) $existing,
            'existing_customer_id' => $existing?->id,
            'eligible' => $contact->isEligibleForImport() && !$existing,
            'import_status' => $contact->import_status,
            'removed' => (bool) $contact->removed_at,
        ];
    }

    /**
     * @param  array{contact_ids?: list<int>, select_all_eligible?: bool, excluded_ids?: list<int>}  $input
     */
    public function startImport(array $input, int $userId): WhatsAppContactSyncRun
    {
        $connection = $this->requireCoexistenceConnection();
        $this->releaseStuckQueuedContacts();
        $this->refreshExistingMatches();

        $lock = Cache::lock($this->lockKey(), 120);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['sync' => ['A WhatsApp contact import is already running for this business.']]);
        }

        $dispatchRunId = null;

        try {
            if (WhatsAppContactSyncRun::query()->whereIn('status', [WhatsAppContactSyncRun::STATUS_QUEUED, WhatsAppContactSyncRun::STATUS_PROCESSING])->exists()) {
                throw ValidationException::withMessages(['sync' => ['A WhatsApp contact import is already running for this business.']]);
            }

            $eligibleQuery = $this->importableQuery($input);
            $eligibleCount = (clone $eligibleQuery)->count();
            $skipped = $this->skippedExistingCount($input);

            $run = WhatsAppContactSyncRun::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'started_by' => $userId,
                'status' => WhatsAppContactSyncRun::STATUS_QUEUED,
                'started_at' => now(),
                'contacts_received' => WhatsAppSyncedContact::query()->count(),
                'eligible_count' => $eligibleCount,
                'excluded_count' => WhatsAppSyncedContact::query()->where('import_status', WhatsAppSyncedContact::STATUS_EXCLUDED)->count(),
            ]);

            if ($eligibleCount === 0) {
                $run->update([
                    'status' => WhatsAppContactSyncRun::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'skipped_existing_count' => $skipped,
                ]);

                return $run->fresh();
            }

            $eligibleQuery->orderBy('id')->chunkById(200, function ($contacts) use ($run) {
                WhatsAppSyncedContact::query()->whereIn('id', $contacts->pluck('id'))->update([
                    'import_status' => WhatsAppSyncedContact::STATUS_QUEUED,
                    'import_run_id' => $run->id,
                    'last_error' => null,
                ]);
            });

            $dispatchRunId = $run->id;
        } finally {
            $lock->release();
        }

        if ($dispatchRunId) {
            ImportWhatsAppContacts::dispatch($dispatchRunId);
        }

        return $run->fresh();
    }

    /**
     * @param  array{contact_ids?: list<int>, select_all_eligible?: bool}  $input
     */
    public function exclude(array $input): int
    {
        $this->requireCoexistenceConnection();

        $query = WhatsAppSyncedContact::query()
            ->whereIn('import_status', [WhatsAppSyncedContact::STATUS_PENDING, WhatsAppSyncedContact::STATUS_FAILED, WhatsAppSyncedContact::STATUS_EXCLUDED]);

        if (!empty($input['select_all_eligible'])) {
            $this->constrainEligible($query);
        } else {
            $contactIds = array_values(array_unique(array_map('intval', $input['contact_ids'] ?? [])));
            if ($contactIds === []) {
                throw ValidationException::withMessages(['contact_ids' => ['Select at least one contact to skip.']]);
            }
            $query->whereIn('id', $contactIds);
        }

        return $query->update(['import_status' => WhatsAppSyncedContact::STATUS_EXCLUDED, 'import_run_id' => null]);
    }

    public function processRun(int $runId): void
    {
        $run = WhatsAppContactSyncRun::withoutGlobalScopes()->find($runId);
        if (!$run) {
            return;
        }

        TenantManager::runAs($run->business_id, function () use ($run) {
            $lock = Cache::lock('whatsapp-contact-sync-run:' . $run->id, 120);
            if (!$lock->get()) {
                ImportWhatsAppContacts::dispatch($run->id)->delay(now()->addSeconds(5));
                return;
            }

            $remaining = false;

            try {
                $run->refresh();
                if (in_array($run->status, [WhatsAppContactSyncRun::STATUS_COMPLETED, WhatsAppContactSyncRun::STATUS_COMPLETED_WITH_FAILURES], true)) {
                    return;
                }

                $run->update(['status' => WhatsAppContactSyncRun::STATUS_PROCESSING]);
                $batch = WhatsAppSyncedContact::query()
                    ->where('import_run_id', $run->id)
                    ->where('import_status', WhatsAppSyncedContact::STATUS_QUEUED)
                    ->orderBy('id')
                    ->limit(self::BATCH_SIZE)
                    ->get();

                $this->importBatch($run, $batch);

                $remaining = WhatsAppSyncedContact::query()
                    ->where('import_run_id', $run->id)
                    ->where('import_status', WhatsAppSyncedContact::STATUS_QUEUED)
                    ->exists();

                if (!$remaining) {
                    $failed = WhatsAppSyncedContact::query()
                        ->where('import_run_id', $run->id)
                        ->where('import_status', WhatsAppSyncedContact::STATUS_FAILED)
                        ->count();

                    $run->update([
                        'status' => $failed > 0 ? WhatsAppContactSyncRun::STATUS_COMPLETED_WITH_FAILURES : WhatsAppContactSyncRun::STATUS_COMPLETED,
                        'completed_at' => now(),
                        'failed_count' => $failed,
                        'last_error' => $failed > 0 ? 'Some contacts could not be imported.' : null,
                    ]);
                }
            } catch (Throwable $e) {
                $run->update([
                    'status' => WhatsAppContactSyncRun::STATUS_FAILED,
                    'completed_at' => now(),
                    'last_error' => $e->getMessage(),
                ]);
                throw $e;
            } finally {
                $lock->release();
            }

            if (!empty($remaining)) {
                ImportWhatsAppContacts::dispatch($run->id);
            }
        });
    }

    public function retryFailed(WhatsAppContactSyncRun $run): WhatsAppContactSyncRun
    {
        $this->requireCoexistenceConnection();

        $lock = Cache::lock($this->lockKey(), 30);
        if (!$lock->get()) {
            throw ValidationException::withMessages(['sync' => ['A WhatsApp contact import is already running for this business.']]);
        }

        try {
            if (WhatsAppContactSyncRun::query()->whereIn('status', [WhatsAppContactSyncRun::STATUS_QUEUED, WhatsAppContactSyncRun::STATUS_PROCESSING])->where('id', '!=', $run->id)->exists()) {
                throw ValidationException::withMessages(['sync' => ['A WhatsApp contact import is already running for this business.']]);
            }

            $retryIds = WhatsAppSyncedContact::query()
                ->where('import_run_id', $run->id)
                ->whereIn('import_status', [WhatsAppSyncedContact::STATUS_FAILED, WhatsAppSyncedContact::STATUS_QUEUED])
                ->pluck('id');

            if ($retryIds->isEmpty()) {
                return $run;
            }

            $run->update([
                'status' => WhatsAppContactSyncRun::STATUS_QUEUED,
                'completed_at' => null,
                'last_error' => null,
            ]);

            WhatsAppSyncedContact::query()->whereIn('id', $retryIds)->update([
                'import_status' => WhatsAppSyncedContact::STATUS_QUEUED,
                'import_run_id' => $run->id,
                'last_error' => null,
            ]);
        } finally {
            $lock->release();
        }

        ImportWhatsAppContacts::dispatch($run->id);

        return $run->fresh();
    }

    public function failRun(int $runId, ?string $error = null): void
    {
        $run = WhatsAppContactSyncRun::withoutGlobalScopes()->find($runId);
        if (!$run) {
            return;
        }

        TenantManager::runAs($run->business_id, function () use ($run, $error) {
            WhatsAppSyncedContact::query()
                ->where('import_run_id', $run->id)
                ->where('import_status', WhatsAppSyncedContact::STATUS_QUEUED)
                ->update([
                    'import_status' => WhatsAppSyncedContact::STATUS_PENDING,
                    'import_run_id' => null,
                    'last_error' => $error ? mb_substr($error, 0, 500) : 'The import stopped before this contact was processed.',
                ]);

            if ($run->isActive() || $run->status === WhatsAppContactSyncRun::STATUS_FAILED) {
                $failed = WhatsAppSyncedContact::query()
                    ->where('import_run_id', $run->id)
                    ->where('import_status', WhatsAppSyncedContact::STATUS_FAILED)
                    ->count();

                $run->update([
                    'status' => $failed > 0 ? WhatsAppContactSyncRun::STATUS_COMPLETED_WITH_FAILURES : WhatsAppContactSyncRun::STATUS_FAILED,
                    'completed_at' => now(),
                    'failed_count' => $failed,
                    'last_error' => $error ?: $run->last_error,
                ]);
            }
        });
    }

    private function importBatch(WhatsAppContactSyncRun $run, $batch): void
    {
        $existingByPhone = $this->customersByPhone($batch->pluck('phone_normalized')->filter()->all(), $batch->pluck('phone')->filter()->all());
        $existingByUser = $this->customersByUserId($batch->pluck('whatsapp_user_id')->filter()->all());
        $imported = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($batch as $contact) {
            try {
                $existing = ($contact->phone_normalized ? ($existingByPhone[$contact->phone_normalized] ?? null) : null)
                    ?? ($contact->whatsapp_user_id ? ($existingByUser[$contact->whatsapp_user_id] ?? null) : null)
                    ?? ($contact->customer_id ? Customer::query()->find($contact->customer_id) : null)
                    ?? $this->findExistingCustomer($contact);

                if ($existing) {
                    $contact->update([
                        'customer_id' => $existing->id,
                        'import_status' => WhatsAppSyncedContact::STATUS_IMPORTED,
                        'last_error' => null,
                    ]);
                    $skipped++;
                    continue;
                }

                $customer = Customer::query()->create([
                    'name' => $contact->displayName(),
                    'phone' => $contact->phone_normalized ? '+' . $contact->phone_normalized : $contact->phone,
                    'whatsapp_user_id' => $contact->whatsapp_user_id,
                    'category' => 'whatsapp',
                ]);

                if ($customer->phone_normalized) {
                    $existingByPhone[$customer->phone_normalized] = $customer;
                }
                if ($customer->whatsapp_user_id) {
                    $existingByUser[$customer->whatsapp_user_id] = $customer;
                }

                $contact->update([
                    'customer_id' => $customer->id,
                    'import_status' => WhatsAppSyncedContact::STATUS_IMPORTED,
                    'last_error' => null,
                ]);
                $imported++;
            } catch (Throwable $e) {
                $contact->update([
                    'import_status' => WhatsAppSyncedContact::STATUS_FAILED,
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ]);
                $failed++;
            }
        }

        $run->increment('imported_count', $imported);
        $run->increment('skipped_existing_count', $skipped);
        $run->increment('failed_count', $failed);
        $run->increment('processed_count', $imported + $skipped + $failed);
    }

    private function upsertContactChunk(WhatsAppConnection $connection, array $items): void
    {
        $parsed = [];
        $userIds = [];
        $phones = [];
        foreach ($items as $item) {
            $payload = is_array($item['contact'] ?? null) ? $item['contact'] : [];
            $userId = trim((string) ($payload['user_id'] ?? '')) ?: null;
            $phone = isset($payload['phone_number']) ? trim((string) $payload['phone_number']) : null;
            $normalized = Customer::normalizePhone($phone);
            $parsed[] = [$item, $payload, $userId, $phone, $normalized];
            if ($userId) {
                $userIds[] = $userId;
            }
            if ($normalized) {
                $phones[] = $normalized;
            }
        }

        $contactsByUser = WhatsAppSyncedContact::query()->whereIn('whatsapp_user_id', $userIds ?: ['__none__'])->get()->keyBy('whatsapp_user_id');
        $contactsByPhone = WhatsAppSyncedContact::query()->whereIn('phone_normalized', $phones ?: ['__none__'])->get()->keyBy('phone_normalized');
        $customersByPhone = $this->customersByPhone($phones, array_filter(array_column(array_column($parsed, 1), 'phone_number')));
        $customersByUser = $this->customersByUserId($userIds);

        foreach ($parsed as [$item, $payload, $userId, $phone, $normalized]) {
            $action = strtolower((string) ($item['action'] ?? 'add'));
            $name = trim((string) ($payload['full_name'] ?? $payload['first_name'] ?? $payload['username'] ?? '')) ?: null;
            $contact = ($userId ? ($contactsByUser[$userId] ?? null) : null)
                ?? ($normalized ? ($contactsByPhone[$normalized] ?? null) : null);

            if ($action === 'remove') {
                $contact?->update([
                    'last_action' => 'remove',
                    'removed_at' => now(),
                    'last_seen_at' => now(),
                ]);
                continue;
            }

            $existingCustomer = ($normalized ? ($customersByPhone[$normalized] ?? null) : null)
                ?? ($userId ? ($customersByUser[$userId] ?? null) : null);

            $attributes = [
                'whatsapp_connection_id' => $connection->id,
                'whatsapp_user_id' => $userId ?: $contact?->whatsapp_user_id,
                'phone' => $phone ?: $contact?->phone,
                'phone_normalized' => $normalized ?: $contact?->phone_normalized,
                'name' => $name ?: $contact?->name,
                'first_name' => $payload['first_name'] ?? $contact?->first_name,
                'username' => $payload['username'] ?? $contact?->username,
                'customer_id' => $existingCustomer?->id ?? $contact?->customer_id,
                'last_action' => 'add',
                'removed_at' => null,
                'last_seen_at' => now(),
            ];

            if (!$normalized && !$userId) {
                $attributes['import_status'] = WhatsAppSyncedContact::STATUS_INELIGIBLE;
            } elseif (!$contact) {
                $attributes['import_status'] = $existingCustomer
                    ? WhatsAppSyncedContact::STATUS_IMPORTED
                    : WhatsAppSyncedContact::STATUS_PENDING;
            } elseif ($contact->import_status === WhatsAppSyncedContact::STATUS_INELIGIBLE && ($normalized || $userId)) {
                $attributes['import_status'] = $existingCustomer
                    ? WhatsAppSyncedContact::STATUS_IMPORTED
                    : WhatsAppSyncedContact::STATUS_PENDING;
            } elseif ($existingCustomer && $contact->import_status === WhatsAppSyncedContact::STATUS_PENDING) {
                $attributes['import_status'] = WhatsAppSyncedContact::STATUS_IMPORTED;
            }

            if ($contact) {
                $contact->update($attributes);
            } else {
                $contact = WhatsAppSyncedContact::query()->create($attributes);
            }

            if ($contact->whatsapp_user_id) {
                $contactsByUser[$contact->whatsapp_user_id] = $contact;
            }
            if ($contact->phone_normalized) {
                $contactsByPhone[$contact->phone_normalized] = $contact;
            }
        }
    }

    private function refreshExistingMatches(): void
    {
        WhatsAppSyncedContact::query()
            ->whereIn('import_status', [WhatsAppSyncedContact::STATUS_PENDING, WhatsAppSyncedContact::STATUS_FAILED, WhatsAppSyncedContact::STATUS_EXCLUDED])
            ->orderBy('id')
            ->chunkById(200, function ($contacts) {
                $byPhone = $this->customersByPhone($contacts->pluck('phone_normalized')->filter()->all(), $contacts->pluck('phone')->filter()->all());
                $byUser = $this->customersByUserId($contacts->pluck('whatsapp_user_id')->filter()->all());
                foreach ($contacts as $contact) {
                    $existing = ($contact->phone_normalized ? ($byPhone[$contact->phone_normalized] ?? null) : null)
                        ?? ($contact->whatsapp_user_id ? ($byUser[$contact->whatsapp_user_id] ?? null) : null)
                        ?? $this->findExistingCustomer($contact);
                    if ($existing) {
                        $contact->update(['customer_id' => $existing->id]);
                    }
                }
            });
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $rawPhones
     * @return array<string, Customer>
     */
    private function customersByPhone(array $phones, array $rawPhones = []): array
    {
        $phones = array_values(array_unique(array_filter($phones)));
        $candidates = $this->phoneCandidates($phones, $rawPhones);
        if ($phones === [] && $candidates === []) {
            return [];
        }

        $customers = Customer::query()
            ->where(function ($query) use ($phones, $candidates) {
                if ($phones !== []) {
                    $query->whereIn('phone_normalized', $phones);
                }
                if ($candidates !== []) {
                    $method = $phones === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('phone', $candidates)->orWhereIn('phone_normalized', $candidates);
                }
            })
            ->get();

        $matched = [];
        foreach ($customers as $customer) {
            $normalized = $customer->phone_normalized ?: Customer::normalizePhone($customer->phone);
            if ($normalized) {
                $matched[$normalized] = $customer;
            }
        }

        return $matched;
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $rawPhones
     * @return list<string>
     */
    private function phoneCandidates(array $phones, array $rawPhones = []): array
    {
        $candidates = [];
        foreach (array_merge($phones, $rawPhones) as $phone) {
            $phone = trim((string) $phone);
            if ($phone === '') {
                continue;
            }
            $normalized = Customer::normalizePhone($phone) ?? preg_replace('/\D+/', '', $phone);
            $candidates[] = $phone;
            $candidates[] = $normalized;
            $candidates[] = '+' . ltrim((string) $normalized, '+');
            if (is_string($normalized) && str_starts_with($normalized, '234') && strlen($normalized) === 13) {
                $candidates[] = '0' . substr($normalized, 3);
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    /**
     * @param  array{contact_ids?: list<int>, select_all_eligible?: bool, excluded_ids?: list<int>}  $input
     */
    private function importableQuery(array $input)
    {
        $query = WhatsAppSyncedContact::query();

        if (!empty($input['select_all_eligible'])) {
            $this->constrainEligible($query);
            if (!empty($input['excluded_ids'])) {
                $query->whereNotIn('id', $input['excluded_ids']);
            }

            return $query;
        }

        $ids = array_values(array_unique(array_map('intval', $input['contact_ids'] ?? [])));
        if ($ids === []) {
            throw ValidationException::withMessages(['contact_ids' => ['Select at least one eligible contact to import.']]);
        }

        return $query->whereIn('id', $ids)
            ->whereNull('removed_at')
            ->whereNull('customer_id')
            ->whereIn('import_status', [
                WhatsAppSyncedContact::STATUS_PENDING,
                WhatsAppSyncedContact::STATUS_FAILED,
                WhatsAppSyncedContact::STATUS_EXCLUDED,
            ])
            ->where(function ($inner) {
                $inner->whereNotNull('phone_normalized')->orWhereNotNull('whatsapp_user_id');
            });
    }

    /**
     * @param  array{contact_ids?: list<int>, select_all_eligible?: bool}  $input
     */
    private function skippedExistingCount(array $input): int
    {
        if (!empty($input['select_all_eligible'])) {
            return WhatsAppSyncedContact::query()->whereNotNull('customer_id')->count();
        }

        $ids = array_values(array_unique(array_map('intval', $input['contact_ids'] ?? [])));

        return WhatsAppSyncedContact::query()->whereIn('id', $ids)->whereNotNull('customer_id')->count();
    }

    private function releaseStuckQueuedContacts(): void
    {
        $activeRunIds = WhatsAppContactSyncRun::query()
            ->whereIn('status', [WhatsAppContactSyncRun::STATUS_QUEUED, WhatsAppContactSyncRun::STATUS_PROCESSING])
            ->pluck('id');

        WhatsAppSyncedContact::query()
            ->where('import_status', WhatsAppSyncedContact::STATUS_QUEUED)
            ->when($activeRunIds->isNotEmpty(), fn ($query) => $query->where(function ($inner) use ($activeRunIds) {
                $inner->whereNull('import_run_id')->orWhereNotIn('import_run_id', $activeRunIds);
            }))
            ->update([
                'import_status' => WhatsAppSyncedContact::STATUS_PENDING,
                'import_run_id' => null,
            ]);
    }

    /** @param  list<string>  $userIds */
    private function customersByUserId(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds === []) {
            return [];
        }

        return Customer::query()->whereIn('whatsapp_user_id', $userIds)->get()->keyBy('whatsapp_user_id')->all();
    }

    private function findExistingCustomer(WhatsAppSyncedContact $contact): ?Customer
    {
        if ($contact->customer_id) {
            $customer = Customer::query()->find($contact->customer_id);
            if ($customer) {
                return $customer;
            }
        }

        $customer = $contact->phone_normalized ? Customer::findByWhatsAppPhone($contact->phone_normalized) : null;

        return $customer ?? Customer::findByWhatsAppUserId($contact->whatsapp_user_id);
    }

    private function eligibleQuery()
    {
        return $this->constrainEligible(WhatsAppSyncedContact::query());
    }

    private function constrainEligible($query)
    {
        return $query->whereNull('removed_at')
            ->whereNull('customer_id')
            ->whereIn('import_status', [
                WhatsAppSyncedContact::STATUS_PENDING,
                WhatsAppSyncedContact::STATUS_FAILED,
            ])
            ->where(function ($inner) {
                $inner->whereNotNull('phone_normalized')->orWhereNotNull('whatsapp_user_id');
            });
    }

    private function activeConnection(): ?WhatsAppConnection
    {
        return WhatsAppConnection::query()
            ->where('status', 'active')
            ->latest('id')
            ->first();
    }

    private function requireCoexistenceConnection(): WhatsAppConnection
    {
        $connection = $this->activeConnection();
        if (!$connection || !$connection->isCoexistence()) {
            throw ValidationException::withMessages([
                'connection' => ['WhatsApp contact synchronization is available only for an active WhatsApp Business App connection.'],
            ]);
        }

        return $connection;
    }

    private function stateFor(?WhatsAppConnection $connection, ?WhatsAppContactSyncRun $run, array $counts): string
    {
        if (!$connection) {
            return 'not_connected';
        }
        if (!$connection->isCoexistence()) {
            return 'cloud_api_only';
        }
        if ($run?->isActive()) {
            return 'processing';
        }
        if (!$connection->contacts_sync_requested_at) {
            return 'waiting_for_meta';
        }
        if (!$connection->contacts_synced_at && $counts['received'] === 0) {
            return 'waiting_for_meta';
        }
        if ($run?->status === WhatsAppContactSyncRun::STATUS_FAILED) {
            return 'failed';
        }
        if ($run?->status === WhatsAppContactSyncRun::STATUS_COMPLETED_WITH_FAILURES) {
            return 'completed_with_failures';
        }
        if ($run?->status === WhatsAppContactSyncRun::STATUS_COMPLETED && $counts['eligible'] === 0) {
            return $run->imported_count > 0 ? 'completed' : 'no_new_contacts';
        }
        if ($counts['eligible'] === 0 && $counts['received'] > 0) {
            return 'no_new_contacts';
        }

        return 'ready';
    }

    private function lockKey(): string
    {
        return 'whatsapp-contact-sync:' . TenantManager::businessId();
    }
}
