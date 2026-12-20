<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp Business app coexistence: keep the mobile app usable, import
 * contacts and chat history, and mirror messages the business sends from
 * the phone after Cloud API onboarding.
 */
class WhatsAppCoexistenceService
{
    public function __construct(
        private WhatsAppCloudApi $api,
        private NotificationService $notifications,
    ) {
    }

    /**
     * Request contacts first, then history. Each Meta sync_type can be
     * started only once; retries only fire a step that never succeeded.
     */
    public function startSync(WhatsAppConnection $connection): bool
    {
        if (!$connection->isCoexistence() || !$connection->access_token_encrypted || !$connection->phone_number_id) {
            return false;
        }

        $ok = true;

        if (!$connection->contacts_sync_requested_at) {
            $ok = $this->requestSync($connection, 'smb_app_state_sync', 'contacts_sync_requested_at', 'contacts_sync_request_id') && $ok;
            $connection->refresh();
        }

        if (!$connection->history_sync_requested_at) {
            $ok = $this->requestSync($connection, 'history', 'history_sync_requested_at', 'history_sync_request_id') && $ok;
        }

        return $ok;
    }

    public function applyStateSync(WhatsAppConnection $connection, array $value): void
    {
        foreach (data_get($value, 'state_sync', []) as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'contact') {
                continue;
            }

            $contact = is_array($item['contact'] ?? null) ? $item['contact'] : [];
            $action = strtolower((string) ($item['action'] ?? 'add'));
            $customer = $this->resolveCustomer(
                $contact['phone_number'] ?? null,
                $contact['user_id'] ?? null,
                $contact['full_name'] ?? $contact['first_name'] ?? $contact['username'] ?? null,
                create: $action !== 'remove',
            );

            if (!$customer) {
                continue;
            }

            if ($action === 'remove') {
                // Keep the CRM record: invoices and payments may already exist.
                continue;
            }

            $updates = [];
            $name = trim((string) ($contact['full_name'] ?? $contact['first_name'] ?? ''));
            if ($name !== '' && ($customer->name === '' || str_starts_with((string) $customer->name, '+') || $customer->name === $customer->whatsapp_user_id)) {
                $updates['name'] = $name;
            }
            if (!empty($contact['user_id']) && $customer->whatsapp_user_id !== $contact['user_id']) {
                $updates['whatsapp_user_id'] = $contact['user_id'];
            }
            if ($updates) {
                $customer->update($updates);
            }
        }

        if (!$connection->contacts_synced_at) {
            $connection->update(['contacts_synced_at' => now()]);
        }
    }

    public function applyHistory(WhatsAppConnection $connection, array $value): void
    {
        foreach (data_get($value, 'history', []) as $chunk) {
            if (!is_array($chunk)) {
                continue;
            }

            $errorCode = (int) data_get($chunk, 'errors.0.code', 0);
            if ($errorCode === 2593109) {
                $connection->update([
                    'history_share_declined_at' => now(),
                    'history_synced_at' => now(),
                    'last_error' => null,
                ]);
                $this->notifications->notify(
                    'whatsapp_connection_failure',
                    'WhatsApp chat history was not shared',
                    'This number is connected. Chat history stayed on the WhatsApp Business app because sharing was declined.',
                    ['connection_id' => $connection->id],
                );
                continue;
            }

            foreach (data_get($chunk, 'threads', []) as $thread) {
                if (!is_array($thread)) {
                    continue;
                }
                $this->importThread($connection, $thread);
            }

            if ((int) data_get($chunk, 'metadata.progress', 0) >= 100) {
                $connection->update(['history_synced_at' => now(), 'last_error' => null]);
                $this->notifications->notify(
                    'whatsapp_history_synced',
                    'WhatsApp chat history imported',
                    'Crediping finished importing recent WhatsApp Business app conversations for this number.',
                    ['connection_id' => $connection->id],
                );
            }
        }

        // Media follow-up history webhooks reuse the messages array.
        foreach (data_get($value, 'messages', []) as $incoming) {
            if (is_array($incoming)) {
                $this->importHistoryMessage($connection, $incoming, data_get($value, 'metadata.display_phone_number'));
            }
        }
        foreach (data_get($value, 'message_echoes', []) as $echo) {
            if (is_array($echo)) {
                $this->importEcho($connection, $echo, history: true);
            }
        }
    }

    public function applyEchoes(WhatsAppConnection $connection, array $value): void
    {
        foreach (data_get($value, 'message_echoes', []) as $echo) {
            if (is_array($echo)) {
                $this->importEcho($connection, $echo, history: false);
            }
        }
    }

    private function requestSync(WhatsAppConnection $connection, string $syncType, string $requestedAt, string $requestId): bool
    {
        try {
            $result = $this->api->requestSmbAppSync($connection->access_token_encrypted, $connection->phone_number_id, $syncType);
            $connection->update([
                $requestedAt => now(),
                $requestId => $result['request_id'] ?? null,
                'last_error' => null,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning("WhatsApp coexistence {$syncType} sync failed for connection {$connection->id}: {$e->getMessage()}");
            $connection->update(['last_error' => 'WhatsApp Business app sync pending: ' . $e->getMessage()]);

            return false;
        }
    }

    private function importThread(WhatsAppConnection $connection, array $thread): void
    {
        $phone = $thread['id'] ?? data_get($thread, 'context.wa_id');
        $userId = data_get($thread, 'context.user_id');
        $customer = $this->resolveCustomer($phone, $userId, null, create: true);
        if (!$customer) {
            return;
        }

        foreach (data_get($thread, 'messages', []) as $message) {
            if (is_array($message)) {
                $this->storeSyncedMessage($connection, $customer, $message, $connection->display_phone_number);
            }
        }
    }

    private function importHistoryMessage(WhatsAppConnection $connection, array $message, ?string $businessPhone): void
    {
        $from = (string) ($message['from'] ?? '');
        $businessDigits = Customer::normalizePhone((string) $businessPhone) ?? Customer::normalizePhone((string) $connection->display_phone_number);
        $fromDigits = Customer::normalizePhone($from);
        $outbound = $businessDigits && $fromDigits && $fromDigits === $businessDigits;
        $peerPhone = $outbound ? ($message['to'] ?? null) : ($message['from'] ?? null);
        $userId = $outbound ? ($message['to_user_id'] ?? null) : ($message['from_user_id'] ?? null);
        $customer = $this->resolveCustomer($peerPhone, $userId, null, create: true);
        if (!$customer) {
            return;
        }

        $this->storeSyncedMessage($connection, $customer, $message, $businessPhone, $outbound ? 'outbound' : 'inbound');
    }

    private function importEcho(WhatsAppConnection $connection, array $echo, bool $history): void
    {
        $type = (string) ($echo['type'] ?? 'text');
        if ($type === 'revoke') {
            $this->markRevoked((string) data_get($echo, 'revoke.original_message_id'));
            return;
        }
        if ($type === 'edit') {
            $this->applyEdit($echo);
            return;
        }

        $customer = $this->resolveCustomer($echo['to'] ?? null, $echo['to_user_id'] ?? null, null, create: true);
        if (!$customer) {
            return;
        }

        $this->storeSyncedMessage($connection, $customer, $echo, $connection->display_phone_number, 'outbound', $history);
    }

    private function storeSyncedMessage(
        WhatsAppConnection $connection,
        Customer $customer,
        array $payload,
        ?string $businessPhone,
        ?string $direction = null,
        bool $history = true,
    ): void {
        $waId = (string) ($payload['id'] ?? '');
        if ($waId === '') {
            return;
        }

        $conversation = $this->conversationFor($customer, $connection);
        $fromDigits = Customer::normalizePhone((string) ($payload['from'] ?? ''));
        $businessDigits = Customer::normalizePhone((string) ($businessPhone ?: $connection->display_phone_number));
        $direction ??= ($businessDigits && $fromDigits && $fromDigits === $businessDigits) ? 'outbound' : 'inbound';
        $type = (string) ($payload['type'] ?? 'text');
        $timestamp = $this->timestamp($payload['timestamp'] ?? null);
        $status = $this->historyStatus((string) data_get($payload, 'history_context.status', $direction === 'outbound' ? 'sent' : 'delivered'));

        $existing = Message::query()->where('whatsapp_message_id', $waId)->first();
        if ($existing) {
            $wasPlaceholder = ($existing->metadata['raw_type'] ?? '') === 'media_placeholder' || $existing->body === '[media]';
            if ($wasPlaceholder && $type !== 'media_placeholder') {
                $existing->update([
                    'type' => $type,
                    'body' => $this->messageBody($payload),
                    'metadata' => array_merge($existing->metadata ?? [], array_filter([
                        'raw_type' => $type,
                        'media_id' => data_get($payload, "{$type}.id"),
                    ])),
                ]);
            }

            return;
        }

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'customer_id' => $customer->id,
            'direction' => $direction,
            'type' => $type === 'media_placeholder' ? 'media' : $type,
            'body' => $this->messageBody($payload),
            'whatsapp_message_id' => $waId,
            'status' => $status,
            'sent_at' => $timestamp,
            'delivered_at' => in_array($status, ['delivered', 'read'], true) ? $timestamp : null,
            'read_at' => $status === 'read' ? $timestamp : null,
            'metadata' => array_filter([
                'raw_type' => $type,
                'source' => $history ? 'whatsapp_business_app_history' : 'whatsapp_business_app',
                'history' => $history ?: null,
            ]),
        ]);

        $updates = [
            'status' => 'open',
            'whatsapp_connection_id' => $connection->id,
        ];
        if (!$conversation->last_message_at || $timestamp->greaterThan($conversation->last_message_at)) {
            $updates['last_message_at'] = $timestamp;
        }
        $conversation->update($updates);
    }

    private function conversationFor(Customer $customer, WhatsAppConnection $connection): Conversation
    {
        $conversation = Conversation::query()
            ->where('customer_id', $customer->id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->first();

        if ($conversation) {
            return $conversation;
        }

        return Conversation::query()->create([
            'customer_id' => $customer->id,
            'whatsapp_connection_id' => $connection->id,
            'status' => 'open',
        ]);
    }

    private function resolveCustomer(?string $phone, ?string $userId, ?string $name, bool $create): ?Customer
    {
        $normalized = Customer::normalizePhone($phone);
        $customer = $normalized ? Customer::findByWhatsAppPhone($normalized) : null;
        $customer ??= Customer::findByWhatsAppUserId($userId);

        if ($customer) {
            $updates = [];
            if ($userId && !$customer->whatsapp_user_id) {
                $updates['whatsapp_user_id'] = $userId;
            }
            if ($normalized && !$customer->phone) {
                $updates['phone'] = '+' . $normalized;
            }
            if ($updates) {
                $customer->update($updates);
            }

            return $customer;
        }

        if (!$create || (!$normalized && !$userId)) {
            return null;
        }

        return Customer::create([
            'name' => $name ?: ($normalized ? '+' . $normalized : (string) $userId),
            'phone' => $normalized ? '+' . $normalized : null,
            'whatsapp_user_id' => $userId,
            'category' => 'whatsapp',
        ]);
    }

    private function markRevoked(string $originalId): void
    {
        if ($originalId === '') {
            return;
        }

        $message = Message::query()->where('whatsapp_message_id', $originalId)->first();
        $message?->update([
            'body' => 'This message was deleted.',
            'metadata' => array_merge($message->metadata ?? [], ['revoked' => true]),
        ]);
    }

    private function applyEdit(array $echo): void
    {
        $originalId = (string) data_get($echo, 'edit.original_message_id');
        if ($originalId === '') {
            return;
        }

        $message = Message::query()->where('whatsapp_message_id', $originalId)->first();
        if (!$message) {
            return;
        }

        $edited = data_get($echo, 'edit.message', []);
        $message->update([
            'body' => is_array($edited) ? $this->messageBody($edited) : $message->body,
            'metadata' => array_merge($message->metadata ?? [], ['edited' => true]),
        ]);
    }

    private function messageBody(array $payload): string
    {
        $type = (string) ($payload['type'] ?? 'text');

        return (string) (
            data_get($payload, 'text.body')
            ?? (is_string(data_get($payload, 'text')) ? data_get($payload, 'text') : null)
            ?? data_get($payload, "{$type}.caption")
            ?? data_get($payload, 'button.text')
            ?? ($type === 'media_placeholder' ? '[media]' : "[{$type}]")
        );
    }

    private function historyStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'READ', 'PLAYED' => 'read',
            'DELIVERED' => 'delivered',
            'ERROR' => 'failed',
            default => 'sent',
        };
    }

    private function timestamp(mixed $value): Carbon
    {
        if (is_numeric($value)) {
            return Carbon::createFromTimestamp((int) $value);
        }

        return now();
    }
}
