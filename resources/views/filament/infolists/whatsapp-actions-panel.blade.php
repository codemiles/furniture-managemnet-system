@php
    /** @var \App\Models\Order $order */
    $order = $record ?? $getRecord();
    $user = auth()->user();
    $wa = app(\App\Services\WhatsappMessageService::class);
    $order->loadMissing(['customer', 'whatsappLogs.user']);

    $buttons = [];

    if ($order->internal_status->isApprovedOrLater()) {
        $buttons[] = [
            'action' => 'send_whatsapp',
            'label' => 'Send Invoice (WhatsApp)',
            'type' => 'invoice',
            'color' => '#15803d',
        ];
    }

    if ($wa->canShowRevisedButton($user, $order)) {
        $buttons[] = [
            'action' => 'send_revised_whatsapp',
            'label' => 'Send Revised Invoice (WhatsApp)',
            'type' => 'revised_invoice',
            'color' => '#b45309',
        ];
    }

    if ($wa->canShowAllPaidButton($user, $order)) {
        $buttons[] = [
            'action' => 'send_all_paid_whatsapp',
            'label' => 'Send ALL PAID Invoice (WhatsApp)',
            'type' => 'all_paid_invoice',
            'color' => '#047857',
        ];
    }

    if ($order->internal_status === \App\Enums\OrderStatus::ReadyToDelivery) {
        $buttons[] = [
            'action' => 'notify_ready_whatsapp',
            'label' => 'Notify Customer Ready (WhatsApp)',
            'type' => 'ready_to_deliver',
            'color' => '#0369a1',
        ];
    }

    $servicingType = $wa->servicingMessageTypeFor($order);
    if ($servicingType !== null) {
        $buttons[] = [
            'action' => 'send_servicing_whatsapp',
            'label' => $servicingType === 'servicing_opened'
                ? 'Servicing Update: Received (WhatsApp)'
                : 'Servicing Update: Completed (WhatsApp)',
            'type' => $servicingType,
            'color' => '#6d28d9',
        ];
    }

    if ($wa->canShowCancelledButton($user, $order)) {
        $buttons[] = [
            'action' => 'send_cancelled_whatsapp',
            'label' => 'Order Cancelled (WhatsApp)',
            'type' => 'order_cancelled',
            'color' => '#b91c1c',
        ];
    }
@endphp

@if (count($buttons) > 0)
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px;">
        @foreach ($buttons as $btn)
            @php $lastOpened = $wa->lastOpenedLabel($order, $btn['type']); @endphp
            <div style="padding:10px 12px;border-radius:10px;border:1px solid #e7e5e4;background:#fafaf9;display:flex;flex-direction:column;gap:6px;">
                <button
                    type="button"
                    wire:click="mountAction('{{ $btn['action'] }}')"
                    style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 12px;border-radius:8px;border:0;background:{{ $btn['color'] }};color:#ffffff;font-size:12.5px;font-weight:700;cursor:pointer;"
                >
                    {{ $btn['label'] }}
                </button>
                <div style="font-size:11.5px;color:{{ $lastOpened ? '#44403c' : '#a8a29e' }};text-align:center;">
                    {{ $lastOpened ?? 'Not opened yet' }}
                </div>
            </div>
        @endforeach
    </div>
@else
    <div style="font-size:12.5px;color:#78716c;">
        WhatsApp customer actions will appear here once the order is approved, ready, delivered, serviced, or cancelled.
    </div>
@endif
