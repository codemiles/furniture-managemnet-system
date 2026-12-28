<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Filament\Resources\ErpNotificationResource;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\PushRetryItem;
use App\Models\PushSubscription;
use App\Models\User;
use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Throwable;

class WebPushService
{
    /**
     * Optional mockable sender closure for tests:
     * fn (PushSubscription $sub, array $payload, array $options): array{success: bool, status_code: int, error: ?string}
     */
    private ?Closure $customSender = null;

    private ?ClientInterface $customHttpClient = null;

    public function setCustomSender(?Closure $sender): void
    {
        $this->customSender = $sender;
    }

    /**
     * Inject a custom PSR-18 HTTP client (e.g. Guzzle MockHandler in tests) so the real
     * Minishlink\WebPush\WebPush constructor, VAPID signing, and encryption execute end-to-end.
     */
    public function setHttpClient(?ClientInterface $client): void
    {
        $this->customHttpClient = $client;
    }

    public function isConfigured(): bool
    {
        return trim((string) config('webpush.vapid.public_key', '')) !== ''
            && trim((string) config('webpush.vapid.private_key', '')) !== '';
    }

    public function publicKey(): string
    {
        return trim((string) config('webpush.vapid.public_key', ''));
    }

    public function subscribe(
        User $user,
        string $endpoint,
        string $publicKey,
        string $authToken,
        string $contentEncoding = 'aes128gcm',
        ?string $deviceName = null,
        ?string $previousEndpoint = null,
    ): PushSubscription {
        $cleanEndpoint = trim($endpoint);
        $hash = PushSubscription::hashEndpoint($cleanEndpoint);
        $cleanDeviceName = $deviceName ? mb_strimwidth(trim($deviceName), 0, 120, '') : null;

        // If the same phone reconnected with a new endpoint, remove its old endpoint row so it never receives duplicates
        $cleanPrev = trim((string) ($previousEndpoint ?? ''));
        if ($cleanPrev !== '' && $cleanPrev !== $cleanEndpoint) {
            PushSubscription::query()
                ->where('user_id', $user->id)
                ->where('endpoint_hash', PushSubscription::hashEndpoint($cleanPrev))
                ->delete();
        }

        $sub = PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => $user->id,
                'endpoint' => $cleanEndpoint,
                'public_key' => trim($publicKey),
                'auth_token' => trim($authToken),
                'content_encoding' => trim($contentEncoding) ?: 'aes128gcm',
                'device_name' => $cleanDeviceName,
                'last_error' => null,
            ]
        );

        // Prune stale failing rows for this user on the same device class so old dead subscriptions don't pile up
        if ($cleanDeviceName !== null) {
            PushSubscription::query()
                ->where('user_id', $user->id)
                ->where('id', '!=', $sub->id)
                ->where('device_name', $cleanDeviceName)
                ->where(function ($q): void {
                    $q->whereNotNull('last_error')
                        ->orWhere('updated_at', '<', now()->subDays(14));
                })
                ->delete();
        }

        return $sub;
    }

    public function unsubscribeEndpoint(User $user, string $endpoint): int
    {
        $hash = PushSubscription::hashEndpoint($endpoint);

        return PushSubscription::query()
            ->where('user_id', $user->id)
            ->where('endpoint_hash', $hash)
            ->delete();
    }

    /**
     * Build a safe, concise Web Push payload for an ErpNotification (no customer phone or address).
     *
     * @return array{title: string, body: string, url: string, tag: string, icon: string, badge: string}
     */
    public function payloadFromNotification(ErpNotification $notification): array
    {
        $title = trim((string) $notification->title) ?: 'Rahima ERP';
        $body = trim((string) $notification->message);

        // Prepend invoice number if linked to an order and not already present in title/body
        if (in_array($notification->entity_type, ['order', 'change_request', 'servicing', 'delivery_reminder', 'internal_note'], true) && $notification->entity_id) {
            $invoiceNo = Order::withTrashed()->whereKey($notification->entity_id)->value('invoice_no');
            if ($invoiceNo && ! str_contains($title, $invoiceNo) && ! str_contains($body, $invoiceNo)) {
                $body = "{$invoiceNo} · {$body}";
            }
        }

        // Privacy safety net: strip any 11-digit Bangladesh mobile numbers from push body
        $body = preg_replace('/(?:\+?88[\s\-]?)?01[3-9]\d[\s\-]?\d{3}[\s\-]?\d{4}/', '', $body) ?? $body;
        $body = trim(preg_replace('/\s+/', ' ', $body) ?? $body);

        $url = ErpNotificationResource::resolveTargetUrl($notification)
            ?? '/erp/erp-notifications';

        return [
            'title' => mb_strimwidth($title, 0, 80, '...'),
            'body' => mb_strimwidth($body !== '' ? $body : 'Open Rahima ERP to view details.', 0, 160, '...'),
            'url' => $url,
            'tag' => 'erp-notif-'.$notification->id.'-'.time(),
            'icon' => '/images/icon-192.png',
            'badge' => '/images/icon-192.png',
        ];
    }

    /**
     * Queue push delivery to run after the HTTP response is sent, so the user never waits
     * and push failures can never break an order action.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $payload
     */
    public function sendToUserIdsAfterResponse(array $userIds, array $payload): void
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($cleanIds === [] || ! $this->isConfigured()) {
            return;
        }

        if (! Schema::hasTable('push_subscriptions')) {
            return;
        }

        app()->terminating(function () use ($cleanIds, $payload): void {
            try {
                $this->sendToUserIdsNow($cleanIds, $payload, allowRetryQueue: true);
            } catch (Throwable $e) {
                Log::warning('WebPush terminating send failed: '.$e->getMessage());
            }
        });
    }

    public function hasEndpointForUser(User $user, string $endpoint): bool
    {
        if (! Schema::hasTable('push_subscriptions')) {
            return false;
        }

        $clean = trim($endpoint);
        if ($clean === '') {
            return false;
        }

        return PushSubscription::query()
            ->where('user_id', $user->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($clean))
            ->exists();
    }

    public function deviceCountForUser(User $user): int
    {
        if (! Schema::hasTable('push_subscriptions')) {
            return 0;
        }

        return (int) PushSubscription::query()
            ->where('user_id', $user->id)
            ->count();
    }

    /**
     * Deliver a push payload immediately to all active devices of the given user IDs.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $payload
     * @return array{sent: int, failed: int, expired: int, last_status_code: int, last_error: ?string}
     */
    public function sendToUserIdsNow(array $userIds, array $payload, bool $allowRetryQueue = true): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'expired' => 0, 'last_status_code' => 0, 'last_error' => null];

        if (! $this->isConfigured() || ! Schema::hasTable('push_subscriptions')) {
            return $stats;
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($cleanIds === []) {
            return $stats;
        }

        $activeUserIds = User::query()
            ->whereIn('id', $cleanIds)
            ->where('status', UserStatus::Active->value)
            ->pluck('id')
            ->all();

        if ($activeUserIds === []) {
            return $stats;
        }

        $subscriptions = PushSubscription::query()
            ->whereIn('user_id', $activeUserIds)
            ->get();

        foreach ($subscriptions as $sub) {
            $result = $this->deliverSingle($sub, $payload);
            if ($result['success']) {
                $stats['sent']++;
            } elseif (in_array($result['status_code'], [404, 410], true)) {
                $stats['expired']++;
                $stats['last_status_code'] = (int) $result['status_code'];
                $stats['last_error'] = $result['error'] ?? 'Subscription expired';
            } else {
                $stats['failed']++;
                $stats['last_status_code'] = (int) $result['status_code'];
                $stats['last_error'] = $result['error'] ?? 'Push failed';
                if ($allowRetryQueue && Schema::hasTable('push_retry_queue')) {
                    PushRetryItem::query()->create([
                        'subscription_id' => $sub->id,
                        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                        'attempts' => 1,
                        'available_at' => now()->addMinute(),
                        'last_error' => mb_strimwidth((string) ($result['error'] ?? 'Push failed'), 0, 480, ''),
                    ]);
                }
            }
        }

        return $stats;
    }

    /**
     * Schedule a delayed push (e.g. 15-second lock-screen test) for all of a user's active devices.
     *
     * @param  array<string, mixed>  $payload
     */
    public function scheduleDelayedForUser(User $user, array $payload, int $delaySeconds = 15): int
    {
        if (! $this->isConfigured() || ! Schema::hasTable('push_subscriptions') || ! Schema::hasTable('push_retry_queue')) {
            return 0;
        }

        $subs = PushSubscription::query()->where('user_id', $user->id)->get();
        $queued = 0;

        foreach ($subs as $sub) {
            PushRetryItem::query()->create([
                'subscription_id' => $sub->id,
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                'attempts' => 0,
                'available_at' => now()->addSeconds(max(1, $delaySeconds)),
                'last_error' => null,
            ]);
            $queued++;
        }

        return $queued;
    }

    /**
     * Process due retry & delayed-test items from push_retry_queue (called every minute by scheduler).
     */
    public function processRetryQueue(): int
    {
        if (! $this->isConfigured() || ! Schema::hasTable('push_retry_queue')) {
            return 0;
        }

        $items = PushRetryItem::query()
            ->with('subscription.user')
            ->where('available_at', '<=', now())
            ->orderBy('id')
            ->limit(50)
            ->get();

        $processed = 0;
        foreach ($items as $item) {
            $sub = $item->subscription;
            if ($sub && $sub->user && $sub->user->status === UserStatus::Active) {
                $payload = json_decode((string) $item->payload_json, true);
                if (is_array($payload)) {
                    $this->deliverSingle($sub, $payload);
                }
            }
            $item->delete();
            $processed++;
        }

        return $processed;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, status_code: int, error: ?string}
     */
    private function deliverSingle(PushSubscription $sub, array $payload): array
    {
        $options = [
            'TTL' => (int) config('webpush.ttl', 86400),
            'urgency' => (string) config('webpush.urgency', 'high'),
        ];

        try {
            if ($this->customSender !== null) {
                $res = ($this->customSender)($sub, $payload, $options);
                $success = (bool) ($res['success'] ?? false);
                $statusCode = (int) ($res['status_code'] ?? ($success ? 201 : 500));
                $error = $res['error'] ?? null;
            } else {
                $timeout = max(1, (int) config('webpush.timeout', 5));
                $httpClient = $this->customHttpClient ?? new GuzzleClient([
                    'timeout' => $timeout,
                    'connect_timeout' => $timeout,
                ]);
                $psr17Factory = new HttpFactory;

                $webPush = new WebPush(
                    [
                        'VAPID' => [
                            'subject' => (string) config('webpush.vapid.subject', 'mailto:admin@rahimaenterprise.com'),
                            'publicKey' => (string) config('webpush.vapid.public_key', ''),
                            'privateKey' => (string) config('webpush.vapid.private_key', ''),
                        ],
                    ],
                    $options,
                    $httpClient,
                    $psr17Factory,
                    $psr17Factory,
                );

                $subscription = Subscription::create([
                    'endpoint' => $sub->endpoint,
                    'publicKey' => $sub->public_key,
                    'authToken' => $sub->auth_token,
                    'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                ]);

                $report = $webPush->sendOneNotification(
                    $subscription,
                    json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                    $options
                );

                $success = $report->isSuccess();
                $statusCode = (int) ($report->getResponse()?->getStatusCode() ?? ($success ? 201 : 0));
                $error = $success ? null : (string) $report->getReason();
            }

            if ($success) {
                $sub->forceFill([
                    'last_success_at' => now(),
                    'last_error' => null,
                ])->save();

                return ['success' => true, 'status_code' => $statusCode, 'error' => null];
            }

            if (in_array($statusCode, [404, 410], true)) {
                $sub->delete();

                return ['success' => false, 'status_code' => $statusCode, 'error' => 'Subscription expired'];
            }

            $errMsg = mb_strimwidth((string) ($error ?: "HTTP {$statusCode}"), 0, 480, '');
            $sub->forceFill(['last_error' => $errMsg])->save();
            Log::warning("WebPush delivery failed for subscription #{$sub->id} (user #{$sub->user_id}): {$errMsg}");

            return ['success' => false, 'status_code' => $statusCode, 'error' => $errMsg];
        } catch (Throwable $e) {
            $errMsg = mb_strimwidth($e->getMessage(), 0, 480, '');
            $sub->forceFill(['last_error' => $errMsg])->save();
            Log::warning("WebPush exception for subscription #{$sub->id} (user #{$sub->user_id}): {$errMsg}");

            return ['success' => false, 'status_code' => 0, 'error' => $errMsg];
        }
    }
}
