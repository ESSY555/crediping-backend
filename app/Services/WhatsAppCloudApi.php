<?php

namespace App\Services;

use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Tenancy\TenantManager;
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
    public function __construct(
        private ?string $baseUrlOverride = null,
        private ?MetaApiGateway $gateway = null,
        private ?MetaApiCache $cache = null,
    ) {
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
            $response = $this->graph('POST', "{$this->baseUrl()}/{$connection->phone_number_id}/messages", [
                'token' => $connection->access_token_encrypted,
                'json' => $payload,
                'timeout' => 20,
            ], $this->context('messages.send', 'whatsapp_business_messaging', 'essential', $connection, false))->throw();
        } catch (WhatsAppApiException $e) {
            throw $e;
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
        try {
            $phone = $this->phoneNumber($connection->access_token_encrypted, $connection->phone_number_id);

            return !empty($phone['id']);
        } catch (WhatsAppApiException) {
            return false;
        }
    }

    // ------------------------------------------------------ Embedded Signup

    /**
     * Swap the code returned by the Embedded Signup popup for a business
     * token scoped to the WABA the user just shared with us.
     */
    public function exchangeCode(string $code): string
    {
        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/oauth/access_token", [
            'query' => [
                'client_id' => config('services.whatsapp.app_id'),
                'client_secret' => config('services.whatsapp.app_secret'),
                'code' => $code,
            ],
            'timeout' => 20,
        ], $this->context('oauth.access_token', 'oauth', 'essential', null, false)));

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
        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/debug_token", [
            'query' => [
                'input_token' => $token,
                'access_token' => config('services.whatsapp.app_id') . '|' . config('services.whatsapp.app_secret'),
            ],
            'timeout' => 15,
        ], $this->context('oauth.debug_token', 'oauth', 'essential', null, false)));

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
        $businessId = TenantManager::businessId();
        $cache = $this->cache();
        $key = $cache->wabaPhonesKey($businessId, $wabaId);
        $cached = $cache->get($key);
        if (is_array($cached)) {
            app(MetaApiMonitor::class)->recordCacheHit($this->context('waba.phone_numbers', 'whatsapp_business_management', 'standard', null, true) + ['waba_id' => $wabaId, 'business_id' => $businessId]);

            return $cached;
        }

        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$wabaId}/phone_numbers", [
            'token' => $token,
            'query' => ['fields' => 'id,display_phone_number,verified_name,quality_rating,messaging_limit_tier,platform_type,code_verification_status,is_on_biz_app'],
            'timeout' => 15,
        ], $this->context('waba.phone_numbers', 'whatsapp_business_management', 'standard', null, true) + ['waba_id' => $wabaId, 'business_id' => $businessId]));

        $data = $response->json('data', []);
        $cache->put($key, $data, (int) config('meta_api.cache.waba_phones_ttl', 120));

        return $data;
    }

    /** Details for one phone number id. */
    public function phoneNumber(string $token, string $phoneNumberId): array
    {
        $businessId = TenantManager::businessId();
        $cache = $this->cache();
        $key = $cache->phoneKey($businessId, $phoneNumberId);
        $cached = $cache->get($key);
        if (is_array($cached)) {
            app(MetaApiMonitor::class)->recordCacheHit($this->context('phone.get', 'whatsapp_business_management', 'standard', null, true) + ['phone_number_id' => $phoneNumberId, 'business_id' => $businessId]);

            return $cached;
        }

        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$phoneNumberId}", [
            'token' => $token,
            'query' => ['fields' => 'id,display_phone_number,verified_name,quality_rating,messaging_limit_tier,platform_type,code_verification_status,is_on_biz_app'],
            'timeout' => 15,
        ], $this->context('phone.get', 'whatsapp_business_management', 'standard', null, true) + ['phone_number_id' => $phoneNumberId, 'business_id' => $businessId]));

        $data = $response->json() ?? [];
        $cache->put($key, $data, (int) config('meta_api.cache.phone_ttl', 300));

        return $data;
    }

    /** Route the WABA's webhooks (messages, statuses, template updates) to this app. */
    public function subscribeApp(string $token, string $wabaId): void
    {
        $callback = $this->webhookCallbackUrl();
        $verify = (string) config('services.whatsapp.verify_token');

        if ($callback && $verify !== '') {
            try {
                $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$wabaId}/subscribed_apps", [
                    'token' => $token,
                    'json' => [
                        'override_callback_uri' => $callback,
                        'verify_token' => $verify,
                    ],
                    'timeout' => 15,
                ], $this->context('waba.subscribed_apps', 'whatsapp_business_management', 'essential', null, false) + ['waba_id' => $wabaId]));

                return;
            } catch (WhatsAppApiException $e) {
                Log::warning("WhatsApp webhook override failed for WABA {$wabaId}: {$e->getMessage()}");
            }
        }

        $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$wabaId}/subscribed_apps", [
            'token' => $token,
            'timeout' => 15,
        ], $this->context('waba.subscribed_apps', 'whatsapp_business_management', 'essential', null, false) + ['waba_id' => $wabaId]));
    }

    /**
     * Remove our app from the WABA's subscribed apps (used on disconnect).
     */
    public function unsubscribeApp(string $token, string $wabaId): void
    {
        $this->call(fn () => $this->graph('DELETE', "{$this->baseUrl()}/{$wabaId}/subscribed_apps", [
            'token' => $token,
            'timeout' => 20,
        ], $this->context('waba.subscribed_apps', 'whatsapp_business_management', 'standard', null, false) + ['waba_id' => $wabaId]));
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
            $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$phoneNumberId}/register", [
                'token' => $token,
                'json' => ['messaging_product' => 'whatsapp', 'pin' => $pin],
                'timeout' => 20,
            ], $this->context('phone.register', 'whatsapp_business_management', 'essential', null, false) + ['phone_number_id' => $phoneNumberId]));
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
        $response = $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$phoneNumberId}/smb_app_data", [
            'token' => $token,
            'json' => [
                'messaging_product' => 'whatsapp',
                'sync_type' => $syncType,
            ],
            'timeout' => 20,
        ], $this->context('phone.smb_app_data', 'whatsapp_business_management', 'standard', null, false) + ['phone_number_id' => $phoneNumberId]));

        return $response->json() ?? [];
    }

    /**
     * Bill the WABA's conversations to the platform's credit line so the
     * business never sees a Meta payment screen. Uses the platform token.
     */
    public function attachCreditLine(string $wabaId, ?string $wabaCurrency = null): void
    {
        $creditLine = $this->resolveCreditLineId();
        $platformToken = (string) config('services.whatsapp.platform_token');
        if (!$creditLine || $platformToken === '') {
            throw new WhatsAppApiException('Credit line sharing is not configured.', 0, 0);
        }

        $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$creditLine}/whatsapp_credit_sharing_and_attach", [
            'token' => $platformToken,
            'json' => [
                'waba_id' => $wabaId,
                'waba_currency' => $this->creditLineCurrency($wabaCurrency),
            ],
            'timeout' => 20,
        ], $this->context('credit_line.attach', 'app', 'standard', null, false) + ['waba_id' => $wabaId]));
    }

    /**
     * @return array{primary_funding_id?: string|null, currency?: string|null}
     */
    public function wabaBilling(string $token, string $wabaId): array
    {
        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$wabaId}", [
            'token' => $token,
            'query' => ['fields' => 'id,currency,primary_funding_id'],
            'timeout' => 15,
        ], $this->context('waba.billing', 'whatsapp_business_management', 'standard', null, true) + ['waba_id' => $wabaId]));

        return $response->json() ?? [];
    }

    /**
     * Coexistence imports arrive only when the app is subscribed to these
     * webhook fields. Existing subscriptions are preserved.
     */
    public function ensureCoexistenceWebhookFields(): void
    {
        $appId = (string) config('services.whatsapp.app_id');
        $appSecret = (string) config('services.whatsapp.app_secret');
        if ($appId === '' || $appSecret === '') {
            return;
        }

        $required = [
            'messages',
            'message_template_status_update',
            'phone_number_quality_update',
            'account_update',
            'history',
            'smb_app_state_sync',
            'smb_message_echoes',
        ];

        $appToken = $appId . '|' . $appSecret;
        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$appId}/subscriptions", [
            'token' => $appToken,
            'timeout' => 15,
        ], $this->context('app.subscriptions', 'app', 'standard', null, true)));

        $current = collect($response->json('data', []))->firstWhere('object', 'whatsapp_business_account') ?? [];
        $fields = collect($current['fields'] ?? [])
            ->map(fn ($field) => is_array($field) ? ($field['name'] ?? null) : $field)
            ->filter()
            ->values()
            ->all();
        $missing = array_values(array_diff($required, $fields));
        if ($missing === [] && $fields !== []) {
            return;
        }

        $callback = $current['callback_url'] ?? $this->webhookCallbackUrl();
        $verify = (string) config('services.whatsapp.verify_token');
        if (!$callback || $verify === '') {
            throw new WhatsAppApiException('WhatsApp webhook callback is not configured.', 0, 0);
        }

        $this->call(fn () => Http::acceptJson()->asForm()->timeout(15)->post("{$this->baseUrl()}/{$appId}/subscriptions", [
            'access_token' => $appToken,
            'object' => 'whatsapp_business_account',
            'callback_url' => $callback,
            'verify_token' => $verify,
            'fields' => implode(',', array_values(array_unique([...$fields, ...$required]))),
        ]));
    }

    private function resolveCreditLineId(): ?string
    {
        $configured = (string) config('services.whatsapp.credit_line_id');
        if ($configured !== '') {
            return $configured;
        }

        $businessId = (string) config('services.whatsapp.platform_business_id');
        $platformToken = (string) config('services.whatsapp.platform_token');
        if ($businessId === '' || $platformToken === '') {
            return null;
        }

        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$businessId}/extendedcredits", [
            'token' => $platformToken,
            'query' => ['fields' => 'id'],
            'timeout' => 15,
        ], $this->context('credit_line.lookup', 'app', 'standard', null, true)));

        $id = data_get($response->json(), 'data.0.id');

        return $id ? (string) $id : null;
    }

    private function creditLineCurrency(?string $wabaCurrency = null): string
    {
        $supported = ['AUD', 'EUR', 'GBP', 'IDR', 'INR', 'USD'];
        foreach ([$wabaCurrency, config('services.whatsapp.credit_line_currency'), 'USD'] as $candidate) {
            $currency = strtoupper((string) $candidate);
            if (in_array($currency, $supported, true)) {
                return $currency;
            }
        }

        return 'USD';
    }

    /** Submit a template to the WABA; returns Meta's template id and status. */
    public function createTemplate(string $token, string $wabaId, string $name, string $language, string $category, string $body, array $examples = []): array
    {
        $component = ['type' => 'BODY', 'text' => $body];
        if ($examples) {
            $component['example'] = ['body_text' => [$examples]];
        }

        $response = $this->call(fn () => $this->graph('POST', "{$this->baseUrl()}/{$wabaId}/message_templates", [
            'token' => $token,
            'json' => [
                'name' => $name,
                'language' => $language,
                'category' => strtoupper($category),
                'components' => [$component],
            ],
            'timeout' => 20,
        ], $this->context('templates.create', 'whatsapp_business_management', 'standard', null, false) + ['waba_id' => $wabaId]));

        $this->cache()->forgetWaba(TenantManager::businessId(), $wabaId);

        return ['id' => $response->json('id'), 'status' => strtolower((string) $response->json('status', 'pending'))];
    }

    /** Existing templates on a WABA keyed by name. */
    public function templates(string $token, string $wabaId): array
    {
        $businessId = TenantManager::businessId();
        $cache = $this->cache();
        $key = $cache->templatesKey($businessId, $wabaId);
        $cached = $cache->get($key);
        if (is_array($cached)) {
            app(MetaApiMonitor::class)->recordCacheHit($this->context('templates.list', 'whatsapp_business_management', 'background', null, true) + ['waba_id' => $wabaId, 'business_id' => $businessId]);

            return $cached;
        }

        $response = $this->call(fn () => $this->graph('GET', "{$this->baseUrl()}/{$wabaId}/message_templates", [
            'token' => $token,
            'query' => ['fields' => 'id,name,status,language,category', 'limit' => 200],
            'timeout' => 20,
        ], $this->context('templates.list', 'whatsapp_business_management', 'background', null, true) + ['waba_id' => $wabaId, 'business_id' => $businessId]));

        $data = collect($response->json('data', []))->keyBy('name')->all();
        $cache->put($key, $data, (int) config('meta_api.cache.templates_ttl', 600));

        return $data;
    }

    private function gateway(): MetaApiGateway
    {
        return $this->gateway ??= app(MetaApiGateway::class);
    }

    private function cache(): MetaApiCache
    {
        return $this->cache ??= app(MetaApiCache::class);
    }

    /**
     * @param  array{token?: string|null, query?: array, json?: array, timeout?: int}  $options
     */
    private function graph(string $method, string $url, array $options, array $context): \Illuminate\Http\Client\Response
    {
        if (!config('meta_api.protection_enabled') && !config('meta_api.monitoring_enabled')) {
            $pending = Http::acceptJson()->timeout((int) ($options['timeout'] ?? 20));
            if (!empty($options['token'])) {
                $pending = $pending->withToken($options['token']);
            }

            return match (strtoupper($method)) {
                'GET' => $pending->get($url, $options['query'] ?? []),
                'POST' => $pending->post($url, $options['json'] ?? []),
                'DELETE' => $pending->delete($url, $options['query'] ?? []),
                default => $pending->send($method, $url),
            };
        }

        try {
            return $this->gateway()->send($method, $url, $options, $context);
        } catch (WhatsAppApiException $e) {
            throw $e;
        }
    }

    private function context(string $endpoint, string $family, string $priority, ?WhatsAppConnection $connection, bool $idempotent): array
    {
        return [
            'endpoint' => $endpoint,
            'family' => $family,
            'priority' => $priority,
            'idempotent' => $idempotent,
            'business_id' => $connection?->business_id ?? TenantManager::businessId(),
            'connection_id' => $connection?->id,
            'waba_id' => $connection?->business_account_id,
            'phone_number_id' => $connection?->phone_number_id,
        ];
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
        } catch (WhatsAppApiException $e) {
            throw $e;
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
