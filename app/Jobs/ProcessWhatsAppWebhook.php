<?php

namespace App\Jobs;

use App\Models\WhatsAppConnection;
use App\Services\WhatsAppCoexistenceService;
use App\Services\WhatsAppOnboardingService;
use App\Services\WhatsAppService;
use App\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Processes one WhatsApp webhook payload. Each entry/change is resolved to a
 * tenant — message events through the receiving phone number id, account
 * level events (templates, quality, restrictions) through the WABA id — so
 * cross-tenant leakage is impossible even though the webhook itself is
 * unauthenticated.
 */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public array $payload)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(WhatsAppService $service, WhatsAppOnboardingService $onboarding, ?WhatsAppCoexistenceService $coexistence = null): void
    {
        $coexistence ??= app(WhatsAppCoexistenceService::class);

        foreach (data_get($this->payload, 'entry', []) as $entry) {
            $wabaId = (string) data_get($entry, 'id', '');

            foreach (data_get($entry, 'changes', []) as $change) {
                $field = (string) data_get($change, 'field', 'messages');
                $value = data_get($change, 'value', []);
                if (! is_array($value)) {
                    $value = [];
                }

                if ($field === '' || $field === 'messages') {
                    $this->handleMessages($service, $value);
                    continue;
                }

                if (in_array($field, ['history', 'smb_app_state_sync', 'smb_message_echoes'], true)) {
                    $this->handleCoexistenceEvent($coexistence, $field, $wabaId, $value);
                    continue;
                }

                $accountWaba = (string) (data_get($value, 'waba_info.waba_id') ?: $wabaId);
                $this->handleAccountEvent($onboarding, $field, $accountWaba, $value);
            }
        }
    }

    private function handleMessages(WhatsAppService $service, array $value): void
    {
        $phoneId = data_get($value, 'metadata.phone_number_id');
        if (!$phoneId) {
            return;
        }

        // A disconnected row can share a phone number id with the business that
        // currently owns it. Always prefer the live connection.
        $connection = WhatsAppConnection::withoutGlobalScopes()
            ->where('phone_number_id', $phoneId)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'error' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->first();
        if (!$connection) {
            Log::warning("WhatsApp webhook for unknown phone_number_id {$phoneId}");
            return;
        }

        if (!$connection->isActive()) {
            Log::info("WhatsApp webhook received for inactive connection {$connection->id} ({$phoneId})");
            TenantManager::runAs($connection->business_id, function () use ($service, $value) {
                foreach (data_get($value, 'statuses', []) as $status) {
                    $service->applyStatus(
                        (string) data_get($status, 'id'),
                        (string) data_get($status, 'status'),
                        data_get($status, 'errors.0.title') ?? data_get($status, 'errors.0.message'),
                    );
                }
            });
            return;
        }

        TenantManager::runAs($connection->business_id, function () use ($service, $connection, $value) {
            foreach (data_get($value, 'errors', []) as $error) {
                if ((int) data_get($error, 'code') === 131060) {
                    Log::info('WhatsApp coexistence reported an unsupported inbound message; check the WhatsApp Business app.', [
                        'connection_id' => $connection->id,
                    ]);
                }
            }

            foreach (data_get($value, 'messages', []) as $incoming) {
                if ((int) data_get($incoming, 'errors.0.code') === 131060) {
                    Log::info('WhatsApp coexistence reported an unsupported inbound message; check the WhatsApp Business app.', [
                        'connection_id' => $connection->id,
                    ]);
                    continue;
                }
                $service->handleIncoming($connection, $incoming);
            }

            foreach (data_get($value, 'statuses', []) as $status) {
                $service->applyStatus(
                    (string) data_get($status, 'id'),
                    (string) data_get($status, 'status'),
                    data_get($status, 'errors.0.title') ?? data_get($status, 'errors.0.message'),
                );
            }
        });
    }

    private function handleCoexistenceEvent(WhatsAppCoexistenceService $coexistence, string $field, string $wabaId, array $value): void
    {
        $connection = $this->connectionForPhoneOrWaba(
            (string) data_get($value, 'metadata.phone_number_id', ''),
            $wabaId,
        );

        if (!$connection) {
            Log::warning("WhatsApp {$field} webhook for unknown connection");
            return;
        }

        TenantManager::runAs($connection->business_id, function () use ($coexistence, $field, $connection, $value) {
            match ($field) {
                'history' => $coexistence->applyHistory($connection, $value),
                'smb_app_state_sync' => $coexistence->applyStateSync($connection, $value),
                'smb_message_echoes' => $coexistence->applyEchoes($connection, $value),
                default => null,
            };
        });
    }

    private function connectionForPhoneOrWaba(string $phoneId, string $wabaId): ?WhatsAppConnection
    {
        if ($phoneId !== '') {
            $connection = WhatsAppConnection::withoutGlobalScopes()
                ->where('phone_number_id', $phoneId)
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'error' THEN 1 ELSE 2 END")
                ->orderByDesc('id')
                ->first();
            if ($connection) {
                return $connection;
            }
        }

        if ($wabaId === '') {
            return null;
        }

        return WhatsAppConnection::withoutGlobalScopes()
            ->where('business_account_id', $wabaId)
            ->where('status', '!=', 'disconnected')
            ->orderByDesc('id')
            ->first();
    }

    private function handleAccountEvent(WhatsAppOnboardingService $onboarding, string $field, string $wabaId, array $value): void
    {
        if ($wabaId === '') {
            return;
        }

        $connections = WhatsAppConnection::withoutGlobalScopes()
            ->where('business_account_id', $wabaId)
            ->where('status', '!=', 'disconnected')
            ->get();

        if ($connections->isEmpty()) {
            Log::info("WhatsApp {$field} webhook for unknown WABA {$wabaId}");
            return;
        }

        foreach ($connections as $connection) {
            // Quality updates name the phone number; apply only to that one.
            if ($field === 'phone_number_quality_update' && !empty($value['display_phone_number'])
                && $connection->display_phone_number && $connection->display_phone_number !== $value['display_phone_number']) {
                continue;
            }

            TenantManager::runAs($connection->business_id, function () use ($onboarding, $field, $connection, $value) {
                match ($field) {
                    'message_template_status_update' => $onboarding->applyTemplateStatus($connection, $value),
                    'phone_number_quality_update' => $onboarding->applyQualityUpdate($connection, $value),
                    'business_capability_update' => $onboarding->applyCapabilityUpdate($connection, $value),
                    'account_update' => $onboarding->applyAccountUpdate($connection, $value),
                    default => Log::info("Unhandled WhatsApp webhook field {$field}"),
                };
            });
        }
    }
}
