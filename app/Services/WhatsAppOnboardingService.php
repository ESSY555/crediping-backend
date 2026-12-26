<?php

namespace App\Services;

use App\Models\Business;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Connect WhatsApp": turns the code from Meta's Embedded Signup v4 popup
 * into a working connection. The business only ever saw a phone number and
 * an OTP; everything below happens on the server:
 *
 *   1. code → business token (scoped to the WABA the user shared)
 *   2. confirm that WABA is one the token was actually granted
 *   3. find the phone number on that WABA
 *   4. subscribe the WABA to our webhook
 *   5. register the number for Cloud API sending
 *   6. bill the WABA to the platform's credit line
 *   7. store the connection
 *   8. submit the platform's standard templates to the WABA
 *
 * Steps 5 and 7 are best-effort: a failure is recorded on the connection and
 * reported, but sending still works and the step can be retried.
 */
class WhatsAppOnboardingService
{
    public function __construct(private WhatsAppCloudApi $api, private NotificationService $notifications)
    {
    }

    public static function isConfigured(): bool
    {
        return (bool) config('services.whatsapp.app_id')
            && (bool) config('services.whatsapp.app_secret')
            && (bool) config('services.whatsapp.embedded_signup_config_id');
    }

    /**
     * @param  array{code: string, waba_id?: string|null, phone_number_id?: string|null, event?: string|null}  $input
     */
    public function connect(Business $business, User $user, array $input): WhatsAppConnection
    {
        if (!self::isConfigured()) {
            throw ValidationException::withMessages(['code' => ['WhatsApp connection is not available yet. Please contact support.']]);
        }

        $reportedWaba = $this->optionalGraphId($input['waba_id'] ?? null, 'WhatsApp account');
        $reportedPhone = $this->optionalGraphId($input['phone_number_id'] ?? null, 'phone number');
        $signupEvent = strtoupper(trim((string) ($input['event'] ?? '')));

        // 1. Token. The popup code is single-use and expires in about five minutes.
        try {
            $token = $this->api->exchangeCode($input['code']);
        } catch (WhatsAppApiException $e) {
            throw ValidationException::withMessages(['code' => ['WhatsApp did not accept the connection. Please try again.']]);
        }

        // 2. WABA. A client-supplied id is accepted only when this token was granted that account.
        $granted = $this->grantedWabas($token);
        if ($reportedWaba && $granted !== [] && !in_array($reportedWaba, $granted, true)) {
            throw ValidationException::withMessages(['code' => ['The WhatsApp account from the signup window does not match the account Meta authorized. Start the connection again.']]);
        }

        $wabaId = $reportedWaba ?: ($granted[0] ?? null);
        if (!$wabaId) {
            throw ValidationException::withMessages(['code' => ['No WhatsApp Business Account was shared. Please complete all steps in the connection window.']]);
        }

        $phone = $this->resolvePhone($token, $wabaId, $reportedPhone);
        if (!$phone) {
            $message = $reportedPhone
                ? 'The phone number from the signup window is not on this WhatsApp account. Start the connection again.'
                : 'No phone number was found on the connected WhatsApp Business Account.';
            throw ValidationException::withMessages(['code' => [$message]]);
        }

        $this->assertNotClaimedElsewhere($business, $phone['id']);

        $coexistence = $signupEvent === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
            || filter_var($phone['is_on_biz_app'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // 3–4. Webhook + registration. Coexistence numbers are already
        // registered on the WhatsApp Business app, so Meta does not want /register.
        $existing = WhatsAppConnection::query()->where('phone_number_id', $phone['id'])->first();
        $pin = $coexistence ? $existing?->pin_encrypted : ($existing?->pin_encrypted ?: str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT));
        try {
            $this->api->subscribeApp($token, $wabaId);
            if (!$coexistence) {
                $this->api->registerPhone($token, $phone['id'], (string) $pin);
            }
        } catch (WhatsAppApiException $e) {
            Log::warning('WhatsApp Embedded Signup could not subscribe or register the number.', [
                'business_id' => $business->id,
                'error' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages(['code' => ['WhatsApp could not finish connecting this number. Please try again.']]);
        }

        // 5. Store (before the best-effort steps so nothing is lost if they fail)
        $connection = WhatsAppConnection::updateOrCreate(
            ['phone_number_id' => $phone['id']],
            [
                'business_account_id' => $wabaId,
                'display_phone_number' => $phone['display_phone_number'] ?? null,
                'verified_name' => $phone['verified_name'] ?? null,
                'quality_rating' => $phone['quality_rating'] ?? null,
                'messaging_limit_tier' => $phone['messaging_limit_tier'] ?? null,
                'platform_type' => $phone['platform_type'] ?? null,
                'is_on_biz_app' => $coexistence,
                'access_token_encrypted' => $token,
                'pin_encrypted' => $pin,
                'status' => 'active',
                'onboarding_source' => WhatsAppConnection::SOURCE_EMBEDDED,
                'onboarding_flow' => $coexistence ? WhatsAppConnection::FLOW_COEXISTENCE : WhatsAppConnection::FLOW_CLOUD_API,
                'connected_by' => $user->id,
                'connected_at' => now(),
                'webhook_subscribed_at' => now(),
                'last_verified_at' => now(),
                'last_error' => $coexistence ? 'Synchronizing WhatsApp Business app contacts and chat history. Keep the WhatsApp Business app open.' : null,
            ],
        );

        // Any older number for this business is superseded.
        WhatsAppConnection::query()->where('id', '!=', $connection->id)->where('status', 'active')
            ->update(['status' => 'disconnected']);

        // 6. Billing to the platform
        $this->attachCreditLine($connection);

        // 7. Templates
        $this->syncTemplates($connection);

        // 8. Coexistence: import Business app contacts and history within 24 hours.
        if ($connection->isCoexistence()) {
            app(WhatsAppCoexistenceService::class)->startSync($connection->fresh());
        }

        return $connection->fresh();
    }

    public function resubscribeWebhooks(WhatsAppConnection $connection): void
    {
        if (!$connection->business_account_id || !$connection->access_token_encrypted) {
            return;
        }

        $this->api->subscribeApp($connection->access_token_encrypted, $connection->business_account_id);
        $connection->update(['webhook_subscribed_at' => now()]);
    }

    /** Best-effort: bill this WABA to Crediping's Meta credit line so the business pays Crediping, not Meta. */
    public function attachCreditLine(WhatsAppConnection $connection): bool
    {
        try {
            $billing = [];
            if ($connection->access_token_encrypted && $connection->business_account_id) {
                try {
                    $billing = $this->api->wabaBilling($connection->access_token_encrypted, $connection->business_account_id);
                } catch (Throwable $e) {
                    Log::info("WhatsApp billing lookup skipped for WABA {$connection->business_account_id}: {$e->getMessage()}");
                }
            }

            $this->api->attachCreditLine($connection->business_account_id, $billing['currency'] ?? null);
            $this->markBillingReady($connection);

            return true;
        } catch (Throwable $e) {
            Log::warning("Credit line attach failed for WABA {$connection->business_account_id}: {$e->getMessage()}");
            $connection->update(['last_error' => 'Billing setup pending: ' . $e->getMessage()]);

            return false;
        }
    }

    private function markBillingReady(WhatsAppConnection $connection): void
    {
        $updates = ['credit_line_attached_at' => now()];
        if (is_string($connection->last_error) && str_starts_with($connection->last_error, 'Billing setup pending:')) {
            $updates['last_error'] = null;
        }
        $connection->update($updates);
    }

    /**
     * Submit the platform template library to the WABA (skipping ones that
     * already exist there) and mirror them as the business's templates so
     * invoices and reminders can use them as soon as Meta approves.
     */
    public function syncTemplates(WhatsAppConnection $connection): int
    {
        $language = (string) config('whatsapp_templates.language', 'en');
        $submitted = 0;

        try {
            $existing = $this->api->templates($connection->access_token_encrypted, $connection->business_account_id);
        } catch (Throwable $e) {
            Log::warning("Template listing failed for WABA {$connection->business_account_id}: {$e->getMessage()}");
            $connection->update(['last_error' => 'Template setup pending: ' . $e->getMessage()]);
            return 0;
        }

        foreach (config('whatsapp_templates.templates', []) as $definition) {
            $template = MessageTemplate::query()->firstOrNew(['name' => $definition['name']]);
            $template->fill([
                'category' => $definition['category'],
                'language' => $language,
                'content' => $definition['content'],
                'whatsapp_template_id' => $definition['name'],
                'is_platform' => true,
            ]);

            $remote = $existing[$definition['name']] ?? null;
            if ($remote) {
                $template->meta_template_id = $remote['id'] ?? $template->meta_template_id;
                $template->status = $this->mapStatus($remote['status'] ?? 'PENDING');
                if (!empty($remote['language'])) {
                    $template->language = $remote['language'];
                }
                $template->save();
                continue;
            }

            try {
                $examples = array_map(fn ($name) => $this->exampleFor($name), $template->placeholders());
                $result = $this->api->createTemplate(
                    $connection->access_token_encrypted, $connection->business_account_id,
                    $definition['name'], $language, $definition['category'], $template->metaBody(), $examples,
                );
                $template->meta_template_id = $result['id'];
                $template->status = $this->mapStatus($result['status']);
                $submitted++;
            } catch (Throwable $e) {
                Log::warning("Template {$definition['name']} submission failed: {$e->getMessage()}");
                $template->status = $template->exists ? $template->status : 'draft';
                $template->rejection_reason = mb_substr($e->getMessage(), 0, 255);
            }
            $template->save();
        }

        $connection->update(['templates_synced_at' => now()]);

        return $submitted;
    }

    /** Apply a message_template_status_update webhook. */
    public function applyTemplateStatus(WhatsAppConnection $connection, array $value): void
    {
        $name = $value['message_template_name'] ?? null;
        if (!$name) {
            return;
        }

        $template = MessageTemplate::query()->where('name', $name)->first();
        if (!$template) {
            return;
        }

        $template->update([
            'meta_template_id' => $value['message_template_id'] ?? $template->meta_template_id,
            'status' => $this->mapStatus($value['event'] ?? ''),
            'rejection_reason' => $value['reason'] ?? null,
        ]);

        app(\App\Services\MetaApiCache::class)->forgetWaba($connection->business_id, $connection->business_account_id, $connection->phone_number_id);
    }

    /** Apply a phone_number_quality_update webhook. */
    public function applyQualityUpdate(WhatsAppConnection $connection, array $value): void
    {
        // Events: ONBOARDING, UPGRADE, DOWNGRADE, FLAGGED, UNFLAGGED; current_limit e.g. TIER_1K.
        $event = strtoupper((string) ($value['event'] ?? ''));
        $updates = [];
        if (!empty($value['current_limit'])) {
            $updates['messaging_limit_tier'] = $value['current_limit'];
        }
        if ($event === 'FLAGGED') {
            $updates['quality_rating'] = 'RED';
        } elseif ($event === 'UNFLAGGED') {
            $updates['quality_rating'] = 'GREEN';
        }
        if ($updates) {
            $connection->update($updates);
        }

        app(\App\Services\MetaApiCache::class)->forgetWaba($connection->business_id, $connection->business_account_id, $connection->phone_number_id);

        if ($event === 'FLAGGED') {
            $this->notifications->notify(
                'whatsapp_connection_failure',
                'WhatsApp number flagged',
                'Meta flagged the quality of your WhatsApp number. Sending may be limited until it recovers — avoid messaging customers who did not ask to hear from you.',
                ['connection_id' => $connection->id],
            );
        }
    }

    /** Apply an account_update webhook (bans, restrictions, verification). */
    public function applyAccountUpdate(WhatsAppConnection $connection, array $value): void
    {
        $event = strtoupper((string) ($value['event'] ?? ''));
        if (in_array($event, ['DISABLED_UPDATE', 'ACCOUNT_RESTRICTION', 'ACCOUNT_VIOLATION'], true)) {
            $connection->update(['status' => 'error', 'last_error' => 'Meta restricted this account: ' . ($value['ban_info']['waba_ban_state'] ?? $event)]);
            $this->notifications->connectionFailure($connection, 'Meta restricted your WhatsApp Business Account. Contact support.');
        }

        if (in_array($event, ['PARTNER_REMOVED', 'ACCOUNT_OFFBOARDED'], true)) {
            $reason = $value['disconnection_info']['reason'] ?? $event;
            $connection->update([
                'status' => 'disconnected',
                'access_token_encrypted' => 'revoked',
                'last_error' => 'WhatsApp Business app disconnected this number from Crediping: ' . $reason,
            ]);
            $this->notifications->connectionFailure($connection, 'This WhatsApp number was disconnected from Crediping. You can keep using the WhatsApp Business app, or reconnect from Settings.');
        }
    }

    // ------------------------------------------------------------ helpers

    private function resolvePhone(string $token, string $wabaId, ?string $phoneNumberId): ?array
    {
        $numbers = $this->api->wabaPhoneNumbers($token, $wabaId);

        if ($phoneNumberId) {
            foreach ($numbers as $phone) {
                if ((string) ($phone['id'] ?? '') === $phoneNumberId) {
                    return $phone;
                }
            }

            // The list can lag right after Embedded Signup. Accept a direct
            // lookup only when the WABA has not listed any numbers yet.
            if ($numbers === []) {
                try {
                    $phone = $this->api->phoneNumber($token, $phoneNumberId);
                    if (!empty($phone['id']) && (string) $phone['id'] === $phoneNumberId) {
                        return $phone;
                    }
                } catch (Throwable) {
                    return null;
                }
            }

            return null;
        }

        return $numbers[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function grantedWabas(string $token): array
    {
        try {
            return $this->api->grantedWabaIds($token);
        } catch (Throwable $e) {
            Log::warning('Could not read WhatsApp token scopes during Embedded Signup.', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private function optionalGraphId(mixed $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = trim((string) $value);
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw ValidationException::withMessages(['code' => ["The {$label} from the signup window was not valid. Start the connection again."]]);
        }

        return $id;
    }

    /** One number can only belong to one Crediping business. */
    private function assertNotClaimedElsewhere(Business $business, string $phoneNumberId): void
    {
        $claimed = WhatsAppConnection::withoutGlobalScopes()
            ->where('phone_number_id', $phoneNumberId)
            ->where('business_id', '!=', $business->id)
            ->where('status', '!=', 'disconnected')
            ->exists();

        if ($claimed) {
            throw ValidationException::withMessages(['code' => ['This WhatsApp number is already connected to another Crediping workspace.']]);
        }
    }

    private function mapStatus(string $metaStatus): string
    {
        return match (strtoupper($metaStatus)) {
            'APPROVED', 'ACTIVE' => 'approved',
            'REJECTED' => 'rejected',
            'DISABLED', 'PAUSED' => 'disabled',
            default => 'pending',
        };
    }

    /** Sample values Meta requires for template review. */
    private function exampleFor(string $placeholder): string
    {
        return match ($placeholder) {
            'customer_name', 'name' => 'Kemi Adebayo',
            'business_name', 'company' => 'Pavizs Store',
            'invoice_number' => 'INV-0042',
            'amount', 'total', 'balance_due', 'balance', 'amount_paid' => 'NGN 45,000.00',
            'due_date' => 'Sep 30, 2026',
            'days_overdue' => '5',
            'message' => 'Please confirm if you received invoice INV-0042.',
            default => 'example',
        };
    }
}
