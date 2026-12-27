<?php

namespace App\Http\Controllers;

use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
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

        $stats = $push->sendToUserIdsNow([$user->id], [
            'title' => 'Rahima ERP · Test Notification',
            'body' => 'Phone notifications are working with sound.',
            'url' => '/erp',
            'tag' => 'erp-test-'.time(),
            'icon' => '/images/icon-192.png',
            'badge' => '/images/icon-192.png',
        ], allowRetryQueue: false);

        if ($stats['sent'] < 1) {
            return response()->json([
                'ok' => false,
                'message' => 'No active push subscription found on this device. Tap Enable first.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'sent' => $stats['sent'],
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
                'message' => 'No active push subscription found on this device. Tap Enable first.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'queued' => $queued,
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
