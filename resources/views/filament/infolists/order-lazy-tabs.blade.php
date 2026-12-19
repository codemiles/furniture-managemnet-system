@php
    /** @var \App\Models\Order $order */
    $order = $record ?? $getRecord();
    $isFactory = auth()->user()?->isRole(\App\Enums\UserRole::FactoryManager) === true;
    $activeTab = $this->activeDetailTab ?? null;

    $tabs = [];
    if (! $isFactory) {
        $tabs['payments'] = 'Payments & Delivery';
    }
    $tabs['attachments'] = 'Attachments & Photos';
    $tabs['history'] = 'Status & Revisions';
    if (! $isFactory) {
        $tabs['servicing'] = 'Servicing';
    }
@endphp

<div class="erp-ov-tabs-wrap">
    <div class="erp-ov-tabs-bar" role="tablist" aria-label="Order history tabs">
        @foreach ($tabs as $key => $label)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}"
                wire:click="openDetailTab('{{ $key }}')"
                class="erp-ov-tab-btn {{ $activeTab === $key ? 'is-active' : '' }}"
            >
                {{ $label }}
            </button>
        @endforeach
    </div>

    @if ($activeTab === null)
        <p class="erp-ov-tabs-hint">
            Select a tab to load payment history, photos, status timeline, or servicing records.
        </p>
    @elseif ($activeTab === 'payments' && ! $isFactory)
        @php $order->loadMissing(['paymentTransactions', 'deliveryRecord']); @endphp
        <div class="erp-ov-tab-panel">
            @if ($order->paymentTransactions->isEmpty())
                <p class="erp-ov-tab-empty">No payment transactions recorded yet.</p>
            @else
                @foreach ($order->paymentTransactions as $tx)
                    <div class="erp-ov-ledger-row">
                        <div>
                            <div class="erp-ov-ledger-title">{{ $tx->transaction_type->label() }} &middot; {{ $tx->payment_method->label() }}</div>
                            <div class="erp-ov-ledger-sub">{{ \App\Support\ErpDate::formatDhaka($tx->paid_at, 'd M Y, g:i A') }}</div>
                        </div>
                        <div class="erp-ov-ledger-amount">{{ \App\Support\ErpMoney::format($tx->amount) }}</div>
                    </div>
                @endforeach
            @endif

            @if ($order->deliveryRecord)
                <div class="erp-ov-ledger-row">
                    <div>
                        <div class="erp-ov-ledger-title">Delivery &middot; {{ $order->deliveryRecord->delivery_method }}</div>
                        <div class="erp-ov-ledger-sub">
                            @if ($order->deliveryRecord->driver_name) Driver: {{ $order->deliveryRecord->driver_name }} &middot; @endif
                            @if ($order->deliveryRecord->receiver_name) Receiver: {{ $order->deliveryRecord->receiver_name }} &middot; @endif
                            @if ($order->delivered_at) {{ \App\Support\ErpDate::formatDhaka($order->delivered_at, 'd M Y, g:i A') }} @endif
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @elseif ($activeTab === 'attachments')
        @php
            $order->loadMissing('attachments');
            $files = $isFactory
                ? $order->attachments->reject(fn ($a) => $a->attachment_type->isInvoice())->values()
                : $order->attachments;
        @endphp
        @if ($files->isEmpty())
            <p class="erp-ov-tab-empty">No attachments uploaded.</p>
        @else
            <div class="erp-ov-tab-panel">
                @foreach ($files as $att)
                    <div class="erp-ov-ledger-row">
                        <div>
                            <div class="erp-ov-ledger-title">{{ str($att->attachment_type->value)->replace('_', ' ')->title() }}</div>
                            <div class="erp-ov-ledger-sub">{{ \App\Support\ErpDate::formatDhaka($att->created_at, 'd M Y, g:i A') }}</div>
                        </div>
                        <a href="{{ route('erp.attachments.show', $att) }}" target="_blank" rel="noopener" class="erp-ov-tab-open-btn">
                            Open
                        </a>
                    </div>
                @endforeach
            </div>
        @endif
    @elseif ($activeTab === 'history')
        @php $order->loadMissing(['statusHistory.changedBy', 'revisions.sender', 'changeRequests']); @endphp
        <div class="erp-ov-tab-panel">
            @forelse ($order->statusHistory as $h)
                <div class="erp-ov-ledger-row is-stack">
                    <div class="erp-ov-ledger-title">
                        {{ \App\Enums\OrderStatus::tryFrom((string) $h->to_status)?->label() ?? $h->to_status }}
                        <span class="erp-ov-ledger-muted">&middot; {{ $h->changedBy?->name ?? 'System' }}</span>
                    </div>
                    <div class="erp-ov-ledger-sub">{{ \App\Support\ErpDate::formatDhaka($h->created_at, 'd M Y, g:i A') }}</div>
                    @if ($h->remarks)
                        <div class="erp-ov-ledger-note">{{ $h->remarks }}</div>
                    @endif
                </div>
            @empty
                <p class="erp-ov-tab-empty">No status history recorded yet.</p>
            @endforelse

            @foreach ($order->revisions as $rev)
                <div class="erp-ov-ledger-row is-stack is-warn">
                    <div class="erp-ov-ledger-title">{{ $rev->action_type->label() }} &middot; {{ $rev->sender?->name ?? 'Staff' }}</div>
                    <div class="erp-ov-ledger-note">{{ $rev->message }}</div>
                </div>
            @endforeach

            @foreach ($order->changeRequests as $cr)
                <div class="erp-ov-ledger-row is-stack is-info">
                    <div class="erp-ov-ledger-title">Change Request &middot; {{ $cr->change_reason }}</div>
                    <div class="erp-ov-ledger-note">{{ $cr->change_summary }}</div>
                </div>
            @endforeach
        </div>
    @elseif ($activeTab === 'servicing' && ! $isFactory)
        @php $order->loadMissing('servicingTickets'); @endphp
        @if ($order->servicingTickets->isEmpty())
            <p class="erp-ov-tab-empty">No servicing tickets for this order.</p>
        @else
            <div class="erp-ov-tab-panel">
                @foreach ($order->servicingTickets as $ticket)
                    <div class="erp-ov-ledger-row is-stack">
                        <div class="erp-ov-ledger-title">
                            {{ $ticket->status->label() }} &middot; Cost: {{ \App\Support\ErpMoney::format($ticket->servicing_cost) }}
                        </div>
                        <div class="erp-ov-ledger-note">{{ $ticket->issue_details }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    @endif
</div>
