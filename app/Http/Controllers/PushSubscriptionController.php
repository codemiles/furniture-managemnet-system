<?php

namespace App\Http\Controllers;

use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function status(Request $request, WebPushService $push): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $endpoint = trim((string) $request->input('endpoint', ''));
        $configured = $push->isConfigured();
        $saved = $endpoint !== '' && $push->hasEndpointForUser($user, $endpoint);
        $deviceCount = $push->deviceCountForUser($user);

        return response()->json([
            'ok' => true,
            'configured' => $configured,
            'saved' => $saved,
            'device_count' => $deviceCount,
        ]);
    }

    public function subscribe(Request $request, WebPushService $push): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'max:32'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $sub = $push->subscribe(
            $user,
            $validated['endpoint'],
            $validated['keys']['p256dh'],
            $validated['keys']['auth'],
            $validated['content_encoding'] ?? 'aes128gcm',
            $validated['device_name'] ?? $this->guessDeviceName($request)
        );

        return response()->json([
            'ok' => true,
            'id' => $sub->id,
        ]);
    }

    public function unsubscribe(Request $request, WebPushService $push): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $endpoint = trim((string) $request->input('endpoint', ''));
        if ($endpoint !== '') {
            $push->unsubscribeEndpoint($user, $endpoint);
        }

        return response()->json(['ok' => true]);
    }

    public function sendTest(Request $request, WebPushService $push): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        if (! $push->isConfigured()) {
            return response()->json([
                'ok' => false,
                'message' => 'Push not configured on server yet.',
            ], 422);
        }

        $endpoint = trim((string) $request->input('endpoint', ''));
        if ($endpoint !== '' && ! $push->hasEndpointForUser($user, $endpoint)) {
            return response()->json([
                'ok' => false,
                'code' => 'NOT_SAVED',
                'message' => 'This device is not saved on the server. Tap Reconnect first.',
            ], 422);
        }

        if ($push->deviceCountForUser($user) < 1) {
            return response()->json([
                'ok' => false,
                'code' => 'NO_DEVICES',
                'message' => 'No saved push device found on the server. Tap Reconnect first.',
            ], 422);
        }

        $stats = $push->sendToUserIdsNow([$user->id], [
            'title' => 'Rahima ERP · Test Notification',
            'body' => 'Phone notifications are working with sound.',
            'url' => '/erp',
            'tag' => 'erp-test-'.time(),
            'icon' => '/images/icon-192.png',
            'badge' => '/images/icon-192.png',
        ], allowRetryQueue: false);

        if ($stats['sent'] < 1) {
            $statusCode = (int) ($stats['last_status_code'] ?? 0);
            $errText = trim((string) ($stats['last_error'] ?? ''));

            if ($stats['expired'] > 0) {
                $msg = "Push subscription expired (HTTP {$statusCode}). Tap Reconnect to subscribe again.";
            } elseif ($statusCode > 0) {
                $msg = "Push service rejected the message (HTTP {$statusCode}".($errText !== '' ? ": {$errText}" : '').'). Tap Reconnect.';
            } elseif ($errText !== '') {
                $msg = "Push failed: {$errText}";
            } else {
                $msg = 'Push delivery failed. Tap Reconnect and try again.';
            }

            return response()->json([
                'ok' => false,
                'status_code' => $statusCode,
                'expired' => $stats['expired'] > 0,
                'message' => $msg,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'sent' => $stats['sent'],
            'message' => 'Sent',
        ]);
    }

    public function sendTestDelayed(Request $request, WebPushService $push): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        if (! $push->isConfigured()) {
            return response()->json([
                'ok' => false,
                'message' => 'Push not configured on server yet.',
            ], 422);
        }

        $endpoint = trim((string) $request->input('endpoint', ''));
        if ($endpoint !== '' && ! $push->hasEndpointForUser($user, $endpoint)) {
            return response()->json([
                'ok' => false,
                'code' => 'NOT_SAVED',
                'message' => 'This device is not saved on the server. Tap Reconnect first.',
            ], 422);
        }

        if ($push->deviceCountForUser($user) < 1) {
            return response()->json([
                'ok' => false,
                'code' => 'NO_DEVICES',
                'message' => 'No saved push device found on the server. Tap Reconnect first.',
            ], 422);
        }

        $queued = $push->scheduleDelayedForUser($user, [
            'title' => 'Rahima ERP · Delayed Test',
            'body' => 'Background phone push succeeded while locked.',
            'url' => '/erp',
            'tag' => 'erp-test-delayed-'.time(),
            'icon' => '/images/icon-192.png',
            'badge' => '/images/icon-192.png',
        ], 15);

        if ($queued < 1) {
            return response()->json([
                'ok' => false,
                'message' => 'Could not schedule test — no saved device found. Tap Reconnect first.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'queued' => $queued,
            'message' => 'Test scheduled — lock your phone now (arrives within ~1 minute via scheduler).',
        ]);
    }

    private function guessDeviceName(Request $request): string
    {
        $ua = (string) $request->userAgent();
        if (str_contains($ua, 'Android')) {
            return 'Android Phone';
        }
        if (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad')) {
            return 'iPhone / iPad';
        }
        if (str_contains($ua, 'Windows')) {
            return 'Windows Browser';
        }
        if (str_contains($ua, 'Macintosh')) {
            return 'Mac Browser';
        }

        return 'Web Device';
    }
}
