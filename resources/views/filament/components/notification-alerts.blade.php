@php
    $notifLogoUrl = file_exists(public_path('images/logo-icon.png'))
        ? asset('images/logo-icon.png')
        : asset('images/logo.jpg');
    $pushService = app(\App\Services\WebPushService::class);
    $vapidPublicKey = $pushService->publicKey();
@endphp
<div
    id="erp-live-alert-root"
    data-live-url="{{ route('erp.notifications.live') }}"
    data-user-id="{{ $user->id }}"
    data-initial-unread="{{ $initialUnread ?? 0 }}"
    data-logo-url="{{ $notifLogoUrl }}"
    data-notif-list-url="{{ \App\Filament\Resources\ErpNotificationResource::getUrl('index') }}"
    data-sound-enabled="{{ ($user->notification_sound_enabled ?? true) ? '1' : '0' }}"
    data-vibrate-enabled="{{ ($user->notification_vibrate_enabled ?? true) ? '1' : '0' }}"
    data-sound-soft-ogg="{{ asset('sounds/notify-soft.ogg') }}"
    data-sound-soft-mp3="{{ asset('sounds/notify-soft.mp3') }}"
    data-sound-important-ogg="{{ asset('sounds/notify-important.ogg') }}"
    data-sound-important-mp3="{{ asset('sounds/notify-important.mp3') }}"
    data-vapid-public-key="{{ $vapidPublicKey }}"
    data-push-status-url="{{ route('erp.push.status') }}"
    data-push-subscribe-url="{{ route('erp.push.subscribe') }}"
    data-push-unsubscribe-url="{{ route('erp.push.unsubscribe') }}"
    data-push-test-url="{{ route('erp.push.test') }}"
    data-push-test-delayed-url="{{ route('erp.push.test-delayed') }}"
    data-csrf-token="{{ csrf_token() }}"
>
    <div id="erp-sound-unlock-bar" class="erp-sound-unlock-bar" style="display:none;" role="status">
        <span>🔔 Tap to enable notification sound</span>
    </div>

    <div id="erp-notif-permission-bar" class="erp-notif-permission-bar" style="display:none;">
        <span class="erp-notif-permission-text">Enable browser alerts on this device</span>
        <div class="erp-notif-permission-actions">
            <button type="button" id="erp-enable-alerts-btn" class="erp-notif-enable-btn">Enable</button>
            <button type="button" id="erp-dismiss-alerts-btn" class="erp-notif-dismiss-btn" aria-label="Dismiss">×</button>
        </div>
    </div>
</div>

<script src="{{ asset('js/erp-notifications.js') }}?v=20261228s" defer></script>
