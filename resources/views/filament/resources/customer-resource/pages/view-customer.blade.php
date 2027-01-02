@php
    $customer = $this->record;
    $canEdit = $this->canEditThisCustomer();
    $canCreateOrder = $this->canCreateOrder();
    $canSeeMoney = $this->canSeeMoney();
    $orders = $this->getCustomerOrders();
    $stats = $this->computeStats($orders);
    $address = $this->formatAddress();

    $primaryTel = $this->telUrl($customer->primary_phone);
    $primaryWa = $this->whatsappUrl($customer->primary_phone);
    $altPhone = trim((string) ($customer->alt_phone ?? ''));
    $altTel = $altPhone !== '' ? $this->telUrl($altPhone) : null;
    $altWa = $altPhone !== '' ? $this->whatsappUrl($altPhone) : null;
@endphp

<x-filament-panels::page class="erp-customer-view-page">
    <div class="erp-cview-shell">
        {{-- Top Bar: Back to Customers --}}
        <div class="erp-cview-topbar">
            <a href="{{ $this->getBackUrl() }}" class="erp-cview-back">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                </svg>
                <span>Customers</span>
            </a>

            @if ($canEdit)
                <a href="{{ $this->getEditUrl() }}" class="erp-cview-edit-btn">Edit</a>
            @endif
        </div>

        {{-- 9. Top Profile Card --}}
        <section class="erp-cview-profile-card">
            <div class="erp-cview-profile-head">
                <span class="erp-cust-avatar is-lg" data-tone="{{ $this->avatarTone() }}" aria-hidden="true">
                    {{ $this->initials() }}
                </span>
                <div class="erp-cview-profile-id">
                    <h1 class="erp-cview-name">{{ $customer->full_name }}</h1>
                    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                        <span class="erp-cview-code">{{ $customer->customer_code }}</span>
                        @if ((int) ($customer->edit_count ?? 0) > 0)
                            @php
                                $editorName = $customer->lastEditedBy?->name;
                                $editedAt = $customer->last_edited_at ? \App\Support\ErpDate::formatDhaka($customer->last_edited_at, 'd M, g:i A') : null;
                            @endphp
                            <span
                                style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:0.72rem;font-weight:700;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;"
                                title="{{ $editorName ? 'Last edited by '.$editorName : 'Edited' }}{{ $editedAt ? ' on '.$editedAt : '' }}"
                            >
                                ✎ Edited {{ $customer->edit_count }}x
                                @if ($editorName)
                                    &middot; {{ $editorName }}
                                @endif
                            </span>
                        @endif
                    </div>
                </div>
            </div>

            <div class="erp-cview-contact-list">
                {{-- Primary Phone --}}
                <div class="erp-cview-contact-row">
                    <div class="erp-cview-contact-info">
                        <span class="erp-cview-contact-label">Primary phone</span>
                        <span class="erp-cview-contact-val">{{ $customer->primary_phone }}</span>
                    </div>
                    <div class="erp-cview-contact-actions">
                        @if ($primaryTel)
                            <a href="{{ $primaryTel }}" class="erp-cust-icon-btn is-call" aria-label="Call primary phone" title="Call">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                </svg>
                            </a>
                        @endif
                        @if ($primaryWa)
                            <a href="{{ $primaryWa }}" target="_blank" rel="noopener noreferrer" class="erp-cust-icon-btn is-wa" aria-label="WhatsApp primary phone" title="WhatsApp">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                                </svg>
                            </a>
                        @endif
                    </div>
                </div>

                {{-- Alt Phone (if set) --}}
                @if ($altPhone !== '')
                    <div class="erp-cview-contact-row">
                        <div class="erp-cview-contact-info">
                            <span class="erp-cview-contact-label">Alternate phone</span>
                            <span class="erp-cview-contact-val">{{ $altPhone }}</span>
                        </div>
                        <div class="erp-cview-contact-actions">
                            @if ($altTel)
                                <a href="{{ $altTel }}" class="erp-cust-icon-btn is-call" aria-label="Call alternate phone" title="Call">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                    </svg>
                                </a>
                            @endif
                            @if ($altWa)
                                <a href="{{ $altWa }}" target="_blank" rel="noopener noreferrer" class="erp-cust-icon-btn is-wa" aria-label="WhatsApp alternate phone" title="WhatsApp">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                                    </svg>
                                </a>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Full Address --}}
                @if ($address !== '')
                    <div class="erp-cview-address-row">
                        <span class="erp-cview-contact-label">Address</span>
                        <span class="erp-cview-address-val">{{ $address }}</span>
                    </div>
                @endif
            </div>

            {{-- 12. Primary CTA: "+ New Order for this customer" --}}
            @if ($canCreateOrder)
                <div class="erp-cview-cta-wrap">
                    <a href="{{ $this->getNewOrderUrl() }}" class="erp-cview-new-order-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        <span>New Order for this customer</span>
                    </a>
                </div>
            @endif
        </section>

        {{-- 10. Stats Row (2x2 on phone, 4 in a row on desktop; money only for allowed roles) --}}
        <section class="erp-cview-stats {{ $canSeeMoney ? 'has-money' : 'no-money' }}">
            <div class="erp-cview-stat">
                <span class="erp-cview-stat-label">Orders</span>
                <span class="erp-cview-stat-val">{{ $stats['orders_count'] }}</span>
            </div>

            @if ($canSeeMoney)
                <div class="erp-cview-stat">
                    <span class="erp-cview-stat-label">Total value</span>
                    <span class="erp-cview-stat-val">{{ $this->formatMoney($stats['total_value']) }}</span>
                </div>
                <div class="erp-cview-stat">
                    <span class="erp-cview-stat-label">Paid</span>
                    <span class="erp-cview-stat-val is-paid">{{ $this->formatMoney($stats['paid']) }}</span>
                </div>
                <div class="erp-cview-stat">
                    <span class="erp-cview-stat-label">Due</span>
                    <span class="erp-cview-stat-val {{ $stats['due'] > 0.009 ? 'is-due' : 'is-paid' }}">{{ $this->formatMoney($stats['due']) }}</span>
                </div>
            @endif
        </section>

        {{-- 11. Orders List of this Customer --}}
        <section class="erp-cview-orders-section">
            <div class="erp-cview-section-head">
                <h2 class="erp-cview-section-title">Orders</h2>
                <span class="erp-cview-section-count">{{ $orders->count() }}</span>
            </div>

            @if ($orders->count() === 0)
                <div class="erp-cview-orders-empty">
                    <p>No orders yet for this customer.</p>
                </div>
            @else
                <div class="erp-cview-orders-list" role="list">
                    @foreach ($orders as $order)
                        @php
                            $orderUrl = \App\Filament\Resources\OrderResource::getUrl('view', ['record' => $order]);
                            $dueAmt = (float) ($order->due_amount ?? 0);
                            $isCancelled = $order->internal_status === \App\Enums\OrderStatus::Cancelled;
                        @endphp
                        <a
                            href="{{ $orderUrl }}"
                            class="erp-cview-order-row {{ $isCancelled ? 'is-cancelled' : '' }}"
                            role="listitem"
                            wire:key="cview-ord-{{ $order->id }}"
                        >
                            <span class="erp-cview-order-left">
                                <span class="erp-cview-order-line1">
                                    <span class="erp-cview-order-inv">{{ $order->invoice_no }}</span>
                                    <span class="erp-cview-status-pill" data-tone="{{ $this->statusTone($order->internal_status) }}">
                                        {{ $order->internal_status->label() }}
                                    </span>
                                </span>
                                <span class="erp-cview-order-line2">
                                    {{ $this->modelsSummary($order) }} &middot; {{ $this->formatDate($order->created_at) }}
                                </span>
                            </span>

                            @if ($canSeeMoney)
                                <span class="erp-cview-order-right">
                                    <span class="erp-cview-order-total">{{ $this->formatMoney($order->grand_total) }}</span>
                                    @if (! $isCancelled)
                                        <span class="erp-cview-order-due {{ $dueAmt > 0.009 ? 'is-due' : 'is-paid' }}">
                                            {{ $dueAmt > 0.009 ? 'Due '.$this->formatMoney($dueAmt) : 'All paid ✓' }}
                                        </span>
                                    @endif
                                </span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
