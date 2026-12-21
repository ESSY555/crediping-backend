<?php

namespace App\Services;

use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thin client around the Meta WhatsApp Cloud API. Every call is made with the
 * connection's own access token, which never leaves the server.
 */
class WhatsAppCloudApi
{
    public function __construct(private ?string $baseUrlOverride = null)
    {
    }

    /** Read on every call so configuration changes (and tests) take effect immediately. */
    private function baseUrl(): string
    {
        return rtrim($this->baseUrlOverride ?? config('services.whatsapp.graph_url', 'https://graph.facebook.com/v22.0'), '/');
    }

    /**
     * Send an outbound message and return the WhatsApp message id.
     *
     * @throws WhatsAppApiException
     */
    public function send(WhatsAppConnection $connection, string $to, Message $message): string
    {
        $payload = $this->payloadFor($to, $message);

        try {
            $response = Http::withToken($connection->access_token_encrypted)
                ->acceptJson()
                ->timeout(20)
                ->post("{$this->baseUrl()}/{$connection->phone_number_id}/messages", $payload)
                ->throw();
        } catch (RequestException $e) {
            $error = $e->response?->json('error') ?? [];
            $retryAfter = $e->response?->header('Retry-After');
            $code = (int) ($error['code'] ?? ($e->response ? $e->response->status() : 0));
            throw new WhatsAppApiException(
                self::humanizeError((string) ($error['message'] ?? $e->getMessage()), $code),
                $code,
                $e->response ? $e->response->status() : 0,
                $retryAfter !== null && is_numeric($retryAfter) ? (int) $retryAfter : null,
            );
        }

        $id = $response->json('messages.0.id');
        if (!$id) {
            throw new WhatsAppApiException('WhatsApp API returned no message id.', 0, $response->status());
        }

        return $id;
    }

    /**
     * Verify a connection's credentials by reading the phone number record.
     */
    public function verify(WhatsAppConnection $connection): bool
    {
        $response = Http::withToken($connection->access_token_encrypted)
            ->acceptJson()
            ->timeout(15)
            ->get("{$this->baseUrl()}/{$connection->phone_number_id}");

        return $response->successful();
    }

    // ------------------------------------------------------ Embedded Signup

    /**
     * Swap the code returned by the Embedded Signup popup for a business
     * token scoped to the WABA the user just shared with us.
     */
    public function exchangeCode(string $code): string
    {
        $response = $this->call(fn () => Http::acceptJson()->timeout(20)->get("{$this->baseUrl()}/oauth/access_token", [
            'client_id' => config('services.whatsapp.app_id'),
            'client_secret' => config('services.whatsapp.app_secret'),
            'code' => $code,
        ]));

        $token = $response->json('access_token');
        if (!$token) {
            throw new WhatsAppApiException('Meta did not return an access token for this connection.', 0, $response->status());
        }

        return $token;
    }

    /**
     * WABA ids the token was granted for (used when the popup did not tell
     * us which account the user picked).
     */
    public function grantedWabaIds(string $token): array
    {
        $response = $this->call(fn () => Http::acceptJson()->timeout(15)->get("{$this->baseUrl()}/debug_token", [
            'input_token' => $token,
            'access_token' => config('services.whatsapp.app_id') . '|' . config('services.whatsapp.app_secret'),
        ]));

        $ids = [];
        foreach ($response->json('data.granular_scopes', []) as $scope) {
            if (in_array($scope['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
                $ids = array_merge($ids, $scope['target_ids'] ?? []);
            }
        }

        return array_values(array_unique($ids));
    }

    /** Phone numbers on a WABA, newest first. */
    public function wabaPhoneNumbers(string $token, string $wabaId): array
    {
        $response = $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(15)
            ->get("{$this->baseUrl()}/{$wabaId}/phone_numbers", ['fields' => self::PHONE_FIELDS]));

        return $response->json('data', []);
    }

    /** Details for one phone number id. */
    public function phoneNumber(string $token, string $phoneNumberId): array
    {
        $response = $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(15)
            ->get("{$this->baseUrl()}/{$phoneNumberId}", ['fields' => self::PHONE_FIELDS]));

        return $response->json() ?? [];
    }

    /**
     * Meta now sets the daily limit on the business portfolio. The older
     * phone-level messaging_limit_tier field is no longer returned.
     */
    public static function messagingLimit(array $payload): ?string
    {
        return self::normalizeMessagingLimit(
            $payload['whatsapp_business_manager_messaging_limit']
                ?? $payload['max_daily_conversations_per_business']
                ?? $payload['max_daily_conversation_per_phone']
                ?? $payload['max_daily_messages_limit']
                ?? $payload['messaging_limit_tier']
                ?? $payload['current_limit']
                ?? null
        );
    }

    public static function normalizeMessagingLimit(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            return match ((int) $raw) {
                -1 => 'TIER_UNLIMITED',
                50 => 'TIER_50',
                250 => 'TIER_250',
                1000 => 'TIER_1K',
                2000 => 'TIER_2K',
                10000 => 'TIER_10K',
                100000 => 'TIER_100K',
                default => ((int) $raw) > 0 ? 'TIER_' . (int) $raw : null,
            };
        }

        $value = strtoupper(trim((string) $raw));
        if ($value === 'UNLIMITED') {
            return 'TIER_UNLIMITED';
        }
        if (!str_starts_with($value, 'TIER_') && preg_match('/^(50|250|1K|2K|10K|100K|UNLIMITED|NOT_SET|UNTIERED)$/', $value)) {
            return 'TIER_' . $value;
        }

        return $value !== '' ? $value : null;
    }

    private const PHONE_FIELDS = 'id,display_phone_number,verified_name,quality_rating,messaging_limit_tier,whatsapp_business_manager_messaging_limit,platform_type,code_verification_status,is_on_biz_app';

    /** Route the WABA's webhooks (messages, statuses, template updates) to this app. */
    public function subscribeApp(string $token, string $wabaId): void
    {
        $callback = $this->webhookCallbackUrl();
        $verify = (string) config('services.whatsapp.verify_token');

        if ($callback && $verify !== '') {
            try {
                $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(15)
                    ->post("{$this->baseUrl()}/{$wabaId}/subscribed_apps", [
                        'override_callback_uri' => $callback,
                        'verify_token' => $verify,
                    ]));

                return;
            } catch (WhatsAppApiException $e) {
                Log::warning("WhatsApp webhook override failed for WABA {$wabaId}: {$e->getMessage()}");
            }
        }

        $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(15)->post("{$this->baseUrl()}/{$wabaId}/subscribed_apps"));
    }

    /**
     * Remove our app from the WABA's subscribed apps (used on disconnect).
     */
    public function unsubscribeApp(string $token, string $wabaId): void
    {
        $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(20)
            ->delete("{$this->baseUrl()}/{$wabaId}/subscribed_apps"));
    }

    /** Public HTTPS webhook Meta can reach. Local http:// URLs are skipped. */
    private function webhookCallbackUrl(): ?string
    {
        $base = rtrim((string) config('app.url'), '/');
        if (! str_starts_with($base, 'https://')) {
            return null;
        }

        return $base . '/api/v1/webhooks/whatsapp';
    }

    /**
     * Register the number for Cloud API sending with a two-step PIN. A number
     * that is already registered is not an error. Coexistence numbers skip
     * this call entirely because they are already registered on the Business app.
     */
    public function registerPhone(string $token, string $phoneNumberId, string $pin): void
    {
        try {
            $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(20)
                ->post("{$this->baseUrl()}/{$phoneNumberId}/register", ['messaging_product' => 'whatsapp', 'pin' => $pin]));
        } catch (WhatsAppApiException $e) {
            if (!str_contains(strtolower($e->getMessage()), 'already')) {
                throw $e;
            }
        }
    }

    /**
     * Start a one-time WhatsApp Business app data sync. Meta accepts each
     * sync_type only once per coexistence onboarding.
     *
     * @return array{messaging_product?: string, request_id?: string}
     */
    public function requestSmbAppSync(string $token, string $phoneNumberId, string $syncType): array
    {
        $response = $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(20)
            ->post("{$this->baseUrl()}/{$phoneNumberId}/smb_app_data", [
                'messaging_product' => 'whatsapp',
                'sync_type' => $syncType,
            ]));

        return $response->json() ?? [];
    }

    /**
     * Bill the WABA's conversations to the platform's credit line so the
     * business never sees a Meta payment screen. Uses the platform token.
     */
    public function attachCreditLine(string $wabaId): void
    {
        $creditLine = config('services.whatsapp.credit_line_id');
        $platformToken = config('services.whatsapp.platform_token');
        if (!$creditLine || !$platformToken) {
            throw new WhatsAppApiException('Credit line sharing is not configured.', 0, 0);
        }

        $this->call(fn () => Http::withToken($platformToken)->acceptJson()->timeout(20)
            ->post("{$this->baseUrl()}/{$creditLine}/whatsapp_credit_sharing_and_attach", [
                'waba_id' => $wabaId,
                'waba_currency' => config('services.whatsapp.credit_line_currency', 'NGN'),
            ]));
    }

    /** Submit a template to the WABA; returns Meta's template id and status. */
    public function createTemplate(string $token, string $wabaId, string $name, string $language, string $category, string $body, array $examples = []): array
    {
        $component = ['type' => 'BODY', 'text' => $body];
        if ($examples) {
            $component['example'] = ['body_text' => [$examples]];
        }

        $response = $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(20)
            ->post("{$this->baseUrl()}/{$wabaId}/message_templates", [
                'name' => $name,
                'language' => $language,
                'category' => strtoupper($category),
                'components' => [$component],
            ]));

        return ['id' => $response->json('id'), 'status' => strtolower((string) $response->json('status', 'pending'))];
    }

    /** Existing templates on a WABA keyed by name. */
    public function templates(string $token, string $wabaId): array
    {
        $response = $this->call(fn () => Http::withToken($token)->acceptJson()->timeout(20)
            ->get("{$this->baseUrl()}/{$wabaId}/message_templates", ['fields' => 'id,name,status,language,category', 'limit' => 200]));

        return collect($response->json('data', []))->keyBy('name')->all();
    }

    /**
     * Run a Graph call and turn HTTP errors into WhatsAppApiException.
     *
     * @param  callable(): \Illuminate\Http\Client\Response  $request
     */
    private function call(callable $request): \Illuminate\Http\Client\Response
    {
        try {
            return $request()->throw();
        } catch (RequestException $e) {
            $error = $e->response?->json('error') ?? [];
            $retryAfter = $e->response?->header('Retry-After');
            throw new WhatsAppApiException(
                $error['message'] ?? $e->getMessage(),
                (int) ($error['code'] ?? ($e->response ? $e->response->status() : 0)),
                $e->response ? $e->response->status() : 0,
                $retryAfter !== null && is_numeric($retryAfter) ? (int) $retryAfter : null,
            );
        }
    }

    private function payloadFor(string $to, Message $message): array
    {
        $template = $message->template;

        // Meta-approved templates are sent as template messages so they can be
        // delivered outside the 24h customer service window.
        if ($template && $template->whatsapp_template_id) {
            $variables = $message->metadata['template_variables'] ?? [];
            $parameters = [];
            foreach ($template->placeholders() as $name) {
                $parameters[] = ['type' => 'text', 'text' => self::sanitizeTemplateParam($variables[$name] ?? '')];
            }

            return [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'template',
                'template' => [
                    'name' => $template->whatsapp_template_id,
                    'language' => ['code' => $template->language ?: 'en'],
                    'components' => $parameters ? [['type' => 'body', 'parameters' => $parameters]] : [],
                ],
            ];
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => (string) $message->body],
        ];
    }

    /**
     * Turn Meta error codes that operators hit with inbox free-text into a
     * sentence they can act on. Template / broadcast payloads are unchanged.
     */
    public static function humanizeError(string $message, int $code): string
    {
        if ($code === 131047 || str_contains(strtolower($message), 'more than 24 hours')) {
            return 'WhatsApp only allows free-text replies within 24 hours of the customer\'s last message. Choose an approved template to message them now.';
        }

        return $message;
    }

    /**
     * Meta rejects template parameters that are empty, contain newlines/tabs,
     * or run longer than 1024 characters (#131008 / #132012).
     */
    public static function sanitizeTemplateParam(mixed $value): string
    {
        $val = trim(preg_replace('/[\r\n\t]+/', ' ', (string) $value) ?? '');
        $val = preg_replace('/ {5,}/', '    ', $val) ?? $val;
        if ($val === '') {
            return '-';
        }

        return mb_strlen($val) > 1024 ? mb_substr($val, 0, 1024) : $val;
    }
}

class WhatsAppApiException extends RuntimeException
{
    public function __construct(string $message, int $apiCode = 0, public readonly int $httpStatus = 0, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $apiCode);
    }

    /**
     * Auth/permission errors mean the stored credentials are bad, not the message.
     */
    public function isCredentialError(): bool
    {
        return in_array($this->httpStatus, [401, 403], true) || in_array($this->getCode(), [190, 10, 200], true);
    }

    /**
     * Rate limit or server errors are transient and should trigger queue retries.
     */
    public function isTransient(): bool
    {
        return in_array($this->httpStatus, [429, 500, 502, 503, 504], true)
            || in_array($this->getCode(), [130429, 131056, 131051, 131052, 131053, 1, 2], true);
    }
}
