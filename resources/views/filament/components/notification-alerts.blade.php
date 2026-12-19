<div
    id="erp-live-alert-root"
    data-live-url="{{ route('erp.notifications.live') }}"
    data-user-id="{{ $user->id }}"
    data-initial-unread="{{ $initialUnread ?? 0 }}"
    data-logo-url="{{ asset('images/logo.jpg') }}"
    data-notif-list-url="{{ \App\Filament\Resources\ErpNotificationResource::getUrl('index') }}"
>
    <div id="erp-notif-permission-bar" class="erp-notif-permission-bar" style="display:none;">
        <span class="erp-notif-permission-text">Enable cute alerts &amp; sound on this device</span>
        <div class="erp-notif-permission-actions">
            <button type="button" id="erp-enable-alerts-btn" class="erp-notif-enable-btn">Enable</button>
            <button type="button" id="erp-dismiss-alerts-btn" class="erp-notif-dismiss-btn" aria-label="Dismiss">×</button>
        </div>
    </div>
</div>

<script src="{{ asset('js/erp-notifications.js') }}?v=20261213a" defer></script>
