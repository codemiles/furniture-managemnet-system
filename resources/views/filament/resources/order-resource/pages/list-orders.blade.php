@php
    $canCreate = $this->canCreateOrder();
    $canSeeMoney = $this->canSeeMoney();
    $canFilterSales = $this->canFilterSalesperson();
    $chips = $this->getStatusChips();
    $orders = $this->getOrders();
    $activeFilterCount = $this->getActiveFilterCount();
    $hasSearchOrSheet = $this->hasActiveSearchOrSheetFilter();
    $createUrl = \App\Filament\Resources\OrderResource::getUrl('create');
    $salespeople = $this->getSalespersonOptions();

    $sortOptions = [
        'newest' => 'Newest',
        'delivery_soonest' => 'Delivery soonest',
    ];
    if ($canSeeMoney) {
        $sortOptions['highest_due'] = 'Highest due';
    }
    $sortOptions['oldest'] = 'Oldest';
@endphp

<x-filament-panels::page class="erp-orders-page">
    <div
        class="erp-ord-shell"
        x-data="{ sortOpen: false, filterOpen: false, openMenuId: null }"
        x-on:keydown.escape.window="sortOpen = false; filterOpen = false; openMenuId = null"
    >
        {{-- 1. Single-row Header ("Orders" left, "+ New" phone / "+ New Order" tablet+desktop right) --}}
        <div class="erp-ord-header">
            <h1 class="erp-ord-title">Orders</h1>

            @if ($canCreate)
                <a href="{{ $createUrl }}" class="erp-ord-new-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span class="erp-ord-new-label-phone">New</span>
                    <span class="erp-ord-new-label-wide">New Order</span>
                </a>
            @endif
        </div>

        {{-- 2. Single-row Toolbar (Full-width search + sort + filter sheet with corner badge) --}}
        <div class="erp-ord-toolbar">
            <div class="erp-ord-search-wrap">
                <svg class="erp-ord-search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Search invoice, customer or phone"
                    aria-label="Search invoice, customer or phone"
                    class="erp-ord-search-input"
                >
                @if (trim($search) !== '')
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="erp-ord-search-clear"
                        aria-label="Clear search"
                    >&times;</button>
                @endif
            </div>

            {{-- Sort Dropdown --}}
            <div class="erp-ord-tool-wrap" x-on:click.outside="sortOpen = false">
                <button
                    type="button"
                    class="erp-ord-tool-btn"
                    x-on:click="filterOpen = false; sortOpen = !sortOpen"
                    :aria-expanded="sortOpen.toString()"
                    aria-label="Sort orders: {{ $this->getSortLabel() }}"
                    title="Sort: {{ $this->getSortLabel() }}"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
                    </svg>
                    <span class="erp-ord-tool-label-desktop">{{ $this->getSortLabel() }}</span>
                </button>

                <div x-show="sortOpen" x-cloak x-transition.opacity.duration.120ms class="erp-ord-dropdown" role="menu">
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-ord-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
                        >
                            <span>{{ $sortLabel }}</span>
                            @if ($sort === $sortKey)
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                </svg>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Filter Sheet Trigger --}}
            <div class="erp-ord-tool-wrap">
                <button
                    type="button"
                    class="erp-ord-tool-btn {{ $activeFilterCount > 0 ? 'has-filter' : '' }}"
                    x-on:click="sortOpen = false; filterOpen = true"
                    aria-label="Filter orders"
                    title="Filter orders"
                >
                    <span class="erp-ord-icon-badge-wrap">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 0 1-.659 1.591l-5.432 5.432a2.25 2.25 0 0 0-.659 1.591v2.927a2.25 2.25 0 0 1-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 0 0-.659-1.591L3.659 7.409A2.25 2.25 0 0 1 3 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0 1 12 3Z" />
                        </svg>
                        @if ($activeFilterCount > 0)
                            <span class="erp-ord-filter-badge">{{ $activeFilterCount }}</span>
                        @endif
                    </span>
                    <span class="erp-ord-tool-label-desktop">Filter</span>
                </button>
            </div>
        </div>

        {{-- 3. Horizontally Scrollable Status Chips (with counts, never cut off, auto-scroll active into view) --}}
        <div
            class="erp-ord-chips"
            role="tablist"
            aria-label="Order status"
            x-init="$nextTick(() => { const active = $el.querySelector('.is-active'); if (active) active.scrollIntoView({ inline: 'nearest', block: 'nearest' }); })"
        >
            @foreach ($chips as $chip)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $statusChip === $chip['key'] ? 'true' : 'false' }}"
                    wire:click="setStatusChip('{{ $chip['key'] }}')"
                    x-on:click="$nextTick(() => $el.scrollIntoView({ inline: 'nearest', block: 'nearest', behavior: 'smooth' }))"
                    class="erp-ord-chip {{ $statusChip === $chip['key'] ? 'is-active' : '' }} {{ $chip['key'] === 'overdue' ? 'is-overdue-chip' : '' }}"
                >
                    <span>{{ $chip['label'] }}</span>
                    <span class="erp-ord-chip-count">{{ $chip['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 3b. Compact "Order taken by" quick filter (with count per person) --}}
        @if ($canFilterSales && count($salespeople) > 0)
            <div class="erp-ord-takenby-bar">
                <label class="erp-ord-takenby-label" for="erp-ord-takenby-select">Order taken by</label>
                <select
                    id="erp-ord-takenby-select"
                    wire:model.live="salespersonFilter"
                    class="erp-ord-takenby-select"
                    aria-label="Filter by order taken by"
                >
                    <option value="">All staff ({{ $chips[0]['count'] ?? 0 }})</option>
                    @foreach ($salespeople as $sp)
                        <option value="{{ $sp['id'] }}">{{ $sp['name'] }} ({{ $sp['count'] }})</option>
                    @endforeach
                </select>
                @if ($salespersonFilter !== '')
                    <button
                        type="button"
                        wire:click="$set('salespersonFilter', '')"
                        class="erp-ord-takenby-clear"
                        aria-label="Clear order taken by filter"
                    >Clear</button>
                @endif
            </div>
        @endif

        {{-- 4, 5, 7. Empty State / Mobile+Tablet Rows / Desktop Table --}}
        @if ($orders->count() === 0)
            <div class="erp-ord-empty">
                <div class="erp-ord-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z" />
                    </svg>
                </div>
                @if ($hasSearchOrSheet)
                    <p class="erp-ord-empty-title">No orders match your search</p>
                    <button type="button" wire:click="clearFilters" class="erp-ord-empty-btn-secondary">
                        Clear
                    </button>
                @else
                    <p class="erp-ord-empty-title">{{ $this->getEmptyChipMessage() }}</p>
                    @if ($statusChip === 'all' && $canCreate)
                        <a href="{{ $createUrl }}" class="erp-ord-empty-btn">+ New Order</a>
                    @elseif ($statusChip !== 'all')
                        <button type="button" wire:click="setStatusChip('all')" class="erp-ord-empty-btn-secondary">
                            View all orders
                        </button>
                    @endif
                @endif
            </div>
        @else
            @php
                $invoiceStatuses = $this->getInvoiceStatusesForPage($orders);
            @endphp
            {{-- Phone & Tablet (< 1024px): ~84px 3-line edge-to-edge rows --}}
            <div class="erp-ord-mobile-list" role="list">
                @foreach ($orders as $order)
                    @php
                        $isDeletedRow = $order->trashed();
                        $viewUrl = $isDeletedRow ? '#' : \App\Filament\Resources\OrderResource::getUrl('view', ['record' => $order]);
                        $overdueDays = $this->overdueDays($order);
                        $countdown = $this->deliveryCountdown($order);
                        $dueAmt = (float) ($order->due_amount ?? 0);
                        $isForfeited = $order->payment_status === \App\Enums\PaymentStatus::Forfeited;
                        $isCancelled = $order->internal_status === \App\Enums\OrderStatus::Cancelled;
                        $customerName = $order->customer?->full_name ?? 'Customer';
                        $badge = $this->statusBadge($order);
                        $takenByName = $order->salesManager?->name;
                        $noteCount = max(
                            (int) ($order->visible_internal_notes_count ?? 0),
                            (filled($order->internal_note) || filled($order->internal_voice_note_path)) ? 1 : 0
                        );
                        $unreadNoteCount = (int) ($order->unread_internal_notes_for_current_user_count ?? 0);
                    @endphp
                    <div
                        class="erp-ord-row {{ $overdueDays > 0 ? 'is-overdue' : '' }} {{ $isCancelled || $isDeletedRow ? 'is-cancelled' : '' }}"
                        role="listitem"
                        wire:key="ord-row-{{ $order->id }}"
                    >
                        <a
                            href="{{ $viewUrl }}"
                            @if ($isDeletedRow) onclick="return false;" @endif
                            style="display:flex;flex-direction:column;gap:5px;flex:1 1 auto;min-width:0;text-decoration:none;color:inherit;"
                        >
                            {{-- Line 1: INV-0002 · Customer name | Grand Total (or deadline for Factory) --}}
                            <span class="erp-ord-line erp-ord-line1">
                                <span class="erp-ord-inv-cust">
                                    <span class="erp-ord-inv">{{ $order->invoice_no }}</span>
                                    <span class="erp-ord-sep">&middot;</span>
                                    <span class="erp-ord-cust">{{ $customerName }}</span>
                                </span>
                                @if ($canSeeMoney)
                                    <span class="erp-ord-total">{{ $this->formatMoney($order->grand_total) }}</span>
                                @else
                                    <span class="erp-ord-deadline">{{ $this->relevantDateLabel($order) }}</span>
                                @endif
                            </span>

                            {{-- Line 2: Models summary + Taken by | Due / All paid / Forfeited (hidden for Factory) --}}
                            <span class="erp-ord-line erp-ord-line2">
                                <span class="erp-ord-models">
                                    {{ $this->modelsSummary($order) }}@if ($takenByName) <span class="erp-ord-takenby-inline">&middot; By {{ $takenByName }}</span>@endif
                                </span>
                                @if ($canSeeMoney)
                                    @if ($isDeletedRow)
                                        <span class="erp-ord-due is-muted">Deleted</span>
                                    @elseif ($isForfeited)
                                        <span class="erp-ord-due is-muted">Forfeited</span>
                                    @elseif ($isCancelled)
                                        <span class="erp-ord-due is-muted">Cancelled</span>
                                    @elseif ($dueAmt > 0.009)
                                        <span class="erp-ord-due is-due">Due {{ $this->formatMoney($dueAmt) }}</span>
                                    @else
                                        <span class="erp-ord-due is-paid">All paid &#10003;</span>
                                    @endif
                                @endif
                            </span>

                            {{-- Line 3: Latest-action status pill with icon | Delivery date + live countdown chip --}}
                            <span class="erp-ord-line erp-ord-line3">
                                <span class="erp-ord-status-group">
                                    <span class="erp-ord-status-pill" data-tone="{{ $badge['tone'] }}">
                                        <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">{!! $this->statusIconSvg($badge['icon']) !!}</svg>
                                        <span>{{ $badge['label'] }}</span>
                                    </span>
                                    @php $invInfo = $invoiceStatuses[$order->id] ?? null; @endphp
                                    @if ($invInfo && ! $isDeletedRow)
                                        @if ($invInfo['state'] === 'sent')
                                            <span style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;white-space:nowrap;">
                                                ✓ {{ $invInfo['label'] }}
                                            </span>
                                        @elseif ($invInfo['state'] === 'needs_update')
                                            <span
                                                role="link"
                                                tabindex="0"
                                                onclick="event.preventDefault(); event.stopPropagation(); window.location.href='{{ $viewUrl }}#whatsapp-section';"
                                                style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#fff7ed;color:#c2410c;border:1px solid #fdba74;white-space:nowrap;cursor:pointer;"
                                            >
                                                {{ $invInfo['label'] }}
                                            </span>
                                        @else
                                            <span
                                                role="link"
                                                tabindex="0"
                                                onclick="event.preventDefault(); event.stopPropagation(); window.location.href='{{ $viewUrl }}#whatsapp-section';"
                                                style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#fffbeb;color:#b45309;border:1px solid #fcd34d;white-space:nowrap;cursor:pointer;"
                                            >
                                                {{ $invInfo['label'] }}
                                            </span>
                                        @endif
                                    @endif
                                    @if ($order->factory_qc_verified_at && ! $isDeletedRow)
                                        <span class="erp-ord-qc-pill">Quality Verified</span>
                                    @endif
                                    @if ($unreadNoteCount > 0 && ! $isDeletedRow)
                                        <span class="erp-ord-note-pill is-unread" title="{{ $unreadNoteCount }} unread internal {{ $unreadNoteCount === 1 ? 'message' : 'messages' }}">
                                            <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" /></svg>
                                            <span>{{ $unreadNoteCount }} new</span>
                                        </span>
                                    @elseif ($noteCount > 0 && ! $isDeletedRow)
                                        <span class="erp-ord-note-pill" title="{{ $noteCount }} internal {{ $noteCount === 1 ? 'note' : 'notes' }}">
                                            <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>
                                            <span>{{ $noteCount }}</span>
                                        </span>
                                    @endif
                                </span>
                                <span class="erp-ord-date-group">
                                    @if ($canSeeMoney && ! $isDeletedRow)
                                        <span class="erp-ord-date">{{ $this->relevantDateLabel($order) }}</span>
                                    @endif
                                    @if ($countdown)
                                        <span class="erp-countdown-chip" data-tone="{{ $countdown['tone'] }}">{{ $countdown['text'] }}</span>
                                    @endif
                                </span>
                            </span>

                            @if ($isDeletedRow && filled($order->delete_reason))
                                <span style="font-size:0.75rem;color:#991b1b;">Reason: {{ $order->delete_reason }}</span>
                            @endif
                        </a>

                        @if ($isDeletedRow && $this->isSuperAdmin())
                            <div style="margin-top:6px;display:flex;justify-content:flex-end;">
                                <button
                                    type="button"
                                    wire:click="restoreDeletedOrder({{ $order->id }})"
                                    class="erp-ord-restore-btn"
                                >
                                    Restore order
                                </button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table --}}
            <div class="erp-ord-desktop-table-wrap">
                <table class="erp-ord-table">
                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Customer</th>
                            <th>{{ $this->isFactoryManager() ? 'Model Name' : 'Models' }}</th>
                            <th>Taken By</th>
                            @if ($this->isFactoryManager())
                                <th>Karigor Name</th>
                            @endif
                            <th>Status</th>
                            @if ($canSeeMoney)
                                <th>Payment</th>
                                <th class="erp-ord-th-num">Total</th>
                                <th class="erp-ord-th-num">Due</th>
                            @endif
                            <th>Delivery date</th>
                            <th class="erp-ord-th-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orders as $order)
                            @php
                                $viewUrl = \App\Filament\Resources\OrderResource::getUrl('view', ['record' => $order]);
                                $editUrl = \App\Filament\Resources\OrderResource::getUrl('edit', ['record' => $order]);
                                $canEdit = auth()->user()?->can('update', $order) ?? false;
                                $overdueDays = $this->overdueDays($order);
                                $dueAmt = (float) ($order->due_amount ?? 0);
                                $isCancelled = $order->internal_status === \App\Enums\OrderStatus::Cancelled;
                                $badge = $this->statusBadge($order);
                                $dtNoteCount = max(
                                    (int) ($order->visible_internal_notes_count ?? 0),
                                    (filled($order->internal_note) || filled($order->internal_voice_note_path)) ? 1 : 0
                                );
                                $dtUnreadNoteCount = (int) ($order->unread_internal_notes_for_current_user_count ?? 0);
                            @endphp
                            <tr class="erp-ord-tr {{ $overdueDays > 0 ? 'is-overdue' : '' }} {{ $isCancelled ? 'is-cancelled' : '' }}" wire:key="ord-tr-{{ $order->id }}">
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-ord-table-link erp-ord-table-inv">
                                        {{ $order->invoice_no }}
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-ord-table-link erp-ord-table-cust">
                                        {{ $order->customer?->full_name ?? 'Customer' }}
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-ord-table-link erp-ord-table-models">
                                        {{ $this->modelsSummary($order) }}
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-ord-table-link erp-ord-table-models">
                                        {{ $order->salesManager?->name ?? '—' }}
                                    </a>
                                </td>
                                @if ($this->isFactoryManager())
                                    <td>
                                        <a href="{{ $viewUrl }}" class="erp-ord-table-link erp-ord-table-models">
                                            {{ $order->karigor_name ?: 'Unassigned' }}
                                        </a>
                                    </td>
                                @endif
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-ord-table-link">
                                        <span class="erp-ord-status-group">
                                            <span class="erp-ord-status-pill" data-tone="{{ $badge['tone'] }}">
                                                <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">{!! $this->statusIconSvg($badge['icon']) !!}</svg>
                                                <span>{{ $badge['label'] }}</span>
                                            </span>
                                            @php $dtInvInfo = $invoiceStatuses[$order->id] ?? null; @endphp
                                            @if ($dtInvInfo && ! $order->trashed())
                                                @if ($dtInvInfo['state'] === 'sent')
                                                    <span style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;white-space:nowrap;">
                                                        ✓ {{ $dtInvInfo['label'] }}
                                                    </span>
                                                @elseif ($dtInvInfo['state'] === 'needs_update')
                                                    <span
                                                        role="link"
                                                        tabindex="0"
                                                        onclick="event.preventDefault(); event.stopPropagation(); window.location.href='{{ $viewUrl }}#whatsapp-section';"
                                                        style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#fff7ed;color:#c2410c;border:1px solid #fdba74;white-space:nowrap;cursor:pointer;"
                                                    >
                                                        {{ $dtInvInfo['label'] }}
                                                    </span>
                                                @else
                                                    <span
                                                        role="link"
                                                        tabindex="0"
                                                        onclick="event.preventDefault(); event.stopPropagation(); window.location.href='{{ $viewUrl }}#whatsapp-section';"
                                                        style="display:inline-flex;align-items:center;gap:3px;padding:2px 7px;border-radius:999px;font-size:0.7rem;font-weight:700;background:#fffbeb;color:#b45309;border:1px solid #fcd34d;white-space:nowrap;cursor:pointer;"
                                                    >
                                                        {{ $dtInvInfo['label'] }}
                                                    </span>
                                                @endif
                                            @endif
                                            @if ($order->factory_qc_verified_at)
                                                <span class="erp-ord-qc-pill">Quality Verified</span>
                                            @endif
                                            @if ($dtUnreadNoteCount > 0)
                                                <span class="erp-ord-note-pill is-unread" title="{{ $dtUnreadNoteCount }} unread internal {{ $dtUnreadNoteCount === 1 ? 'message' : 'messages' }}">
                                                    <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" /></svg>
                                                    <span>{{ $dtUnreadNoteCount }} new</span>
                                                </span>
                                            @elseif ($dtNoteCount > 0)
                                                <span class="erp-ord-note-pill" title="{{ $dtNoteCount }} internal {{ $dtNoteCount === 1 ? 'note' : 'notes' }}">
                                                    <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>
                                                    <span>{{ $dtNoteCount }}</span>
                                                </span>
                                            @endif
                                            @if ($overdueDays > 0)
                                                <span class="erp-ord-overdue-text">Overdue {{ $overdueDays }}d</span>
                                            @endif
                                        </span>
                                    </a>
                                </td>
                                @if ($canSeeMoney)
                                    <td>
                                        <a href="{{ $viewUrl }}" class="erp-ord-table-link">
                                            <span class="erp-ord-pay-pill" data-tone="{{ $this->paymentTone($order->payment_status) }}">
                                                {{ $order->payment_status->label() }}
                                            </span>
                                        </a>
                                    </td>
                                    <td class="erp-ord-td-num">
                                        <a href="{{ $viewUrl }}" class="erp-ord-table-link is-right erp-ord-money">
                                            {{ $this->formatMoney($order->grand_total) }}
                                        </a>
                                    </td>
                                    <td class="erp-ord-td-num">
                                        <a href="{{ $viewUrl }}" class="erp-ord-table-link is-right erp-ord-money {{ $dueAmt > 0.009 && ! $isCancelled ? 'is-due' : 'is-paid' }}">
                                            {{ $dueAmt > 0.009 && ! $isCancelled ? $this->formatMoney($dueAmt) : '৳ 0' }}
                                        </a>
                                    </td>
                                @endif
                                <td class="erp-ord-td-date">
                                    @php
                                        $dtCountdown = $this->deliveryCountdown($order);
                                    @endphp
                                    <a href="{{ $order->trashed() ? '#' : $viewUrl }}" @if ($order->trashed()) onclick="return false;" @endif class="erp-ord-table-link erp-ord-table-date">
                                        <span>{{ $this->desktopDeliveryDate($order) }}</span>
                                        @if ($dtCountdown)
                                            <span class="erp-countdown-chip" data-tone="{{ $dtCountdown['tone'] }}" style="margin-left:6px;">{{ $dtCountdown['text'] }}</span>
                                        @endif
                                    </a>
                                </td>
                                <td class="erp-ord-td-actions">
                                    @if ($order->trashed() && $this->isSuperAdmin())
                                        <button
                                            type="button"
                                            wire:click="restoreDeletedOrder({{ $order->id }})"
                                            class="erp-ord-restore-btn"
                                        >
                                            Restore
                                        </button>
                                    @else
                                        <div class="erp-ord-menu-wrap" x-on:click.outside="if (openMenuId === {{ $order->id }}) openMenuId = null">
                                            <button
                                                type="button"
                                                class="erp-ord-kebab-btn"
                                                x-on:click.stop="openMenuId = openMenuId === {{ $order->id }} ? null : {{ $order->id }}"
                                                aria-label="Actions for {{ $order->invoice_no }}"
                                            >
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                                </svg>
                                            </button>
                                            <div
                                                x-show="openMenuId === {{ $order->id }}"
                                                x-cloak
                                                x-transition.opacity.duration.100ms
                                                class="erp-ord-dropdown erp-ord-row-dropdown"
                                                role="menu"
                                            >
                                                <a href="{{ $viewUrl }}" class="erp-ord-dropdown-item" role="menuitem">
                                                    <span>View order</span>
                                                </a>
                                                @if ($canEdit)
                                                    <a href="{{ $editUrl }}" class="erp-ord-dropdown-item" role="menuitem">
                                                        <span>Edit order</span>
                                                    </a>
                                                @endif
                                                @if ($this->isSuperAdmin())
                                                    <button
                                                        type="button"
                                                        role="menuitem"
                                                        wire:click="openDeleteOrder({{ $order->id }})"
                                                        x-on:click="openMenuId = null"
                                                        class="erp-ord-dropdown-item"
                                                        style="color:#b91c1c;"
                                                    >
                                                        <span>Delete order</span>
                                                    </button>
                                                @endif
                                            </div>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- 6. Compact Pagination (25 per page, hidden when <= 25) --}}
            @if ($orders->hasPages())
                <div class="erp-ord-pagination">
                    <button
                        type="button"
                        wire:click="previousPage"
                        @disabled($orders->onFirstPage())
                        class="erp-ord-page-btn"
                    >
                        Previous
                    </button>
                    <span class="erp-ord-page-info">
                        Page {{ $orders->currentPage() }} of {{ $orders->lastPage() }}
                    </span>
                    <button
                        type="button"
                        wire:click="nextPage"
                        @disabled(! $orders->hasMorePages())
                        class="erp-ord-page-btn"
                    >
                        Next
                    </button>
                </div>
            @endif
        @endif

        {{-- Filter Bottom Sheet --}}
        <div
            x-show="filterOpen"
            x-cloak
            x-transition.opacity.duration.150ms
            class="erp-ord-modal-backdrop"
            x-on:click.self="filterOpen = false"
        >
            <div class="erp-ord-sheet" role="dialog" aria-modal="true" aria-label="Filter orders">
                <div class="erp-ord-sheet-header">
                    <h2 class="erp-ord-sheet-title">Filter Orders</h2>
                    <button type="button" class="erp-ord-sheet-close" x-on:click="filterOpen = false" aria-label="Close">&times;</button>
                </div>

                <form wire:submit.prevent="applySheetFilters" x-on:submit="filterOpen = false" class="erp-ord-sheet-body">
                    @if ($canSeeMoney)
                        <label class="erp-ord-field">
                            <span class="erp-ord-field-label">Payment status</span>
                            <select wire:model="paymentFilter" class="erp-ord-select">
                                <option value="">All payment statuses</option>
                                @foreach (\App\Enums\PaymentStatus::cases() as $ps)
                                    <option value="{{ $ps->value }}">{{ $ps->label() }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label class="erp-ord-field">
                            <span class="erp-ord-field-label">Fulfillment source</span>
                            <select wire:model="sourceFilter" class="erp-ord-select">
                                <option value="">All sources</option>
                                @foreach (\App\Enums\FulfillmentSource::cases() as $fs)
                                    <option value="{{ $fs->value }}">{{ $fs->label() }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif

                    @if ($canFilterSales && count($salespeople) > 0)
                        <label class="erp-ord-field">
                            <span class="erp-ord-field-label">Order taken by</span>
                            <select wire:model="salespersonFilter" class="erp-ord-select">
                                <option value="">All staff ({{ $chips[0]['count'] ?? 0 }})</option>
                                @foreach ($salespeople as $sp)
                                    <option value="{{ $sp['id'] }}">{{ $sp['name'] }} ({{ $sp['count'] }})</option>
                                @endforeach
                            </select>
                        </label>
                    @endif

                    <div class="erp-ord-date-grid">
                        <label class="erp-ord-field">
                            <span class="erp-ord-field-label">From date</span>
                            <input type="date" wire:model="dateFrom" class="erp-ord-input">
                        </label>
                        <label class="erp-ord-field">
                            <span class="erp-ord-field-label">To date</span>
                            <input type="date" wire:model="dateTo" class="erp-ord-input">
                        </label>
                    </div>

                    <div class="erp-ord-sheet-footer">
                        <button
                            type="button"
                            wire:click="clearSheetFilters"
                            x-on:click="filterOpen = false"
                            class="erp-ord-btn-cancel"
                        >
                            Reset
                        </button>
                        <button type="submit" class="erp-ord-btn-apply">
                            Apply
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Super Admin Soft-Delete Confirmation Modal --}}
        @if ($deleteModalOrderId && $this->isSuperAdmin())
            <div class="erp-stk-modal-backdrop" wire:click.self="closeDeleteOrder" role="dialog" aria-modal="true" aria-label="Delete Order">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">Delete {{ $deleteModalInvoiceNo }}?</h2>
                        <button type="button" wire:click="closeDeleteOrder" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>
                    <div class="erp-stk-modal-body">
                        <p style="margin:0 0 10px;font-size:0.84rem;color:#57534e;line-height:1.45;">
                            This soft-deletes the order and removes it from lists, totals, and reports. Items, payments, history, and files remain intact and can be restored from the Deleted filter.
                        </p>
                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Reason for deleting</label>
                            <textarea rows="2" wire:model="deleteReason" placeholder="e.g. Duplicate test order" class="erp-stk-input"></textarea>
                        </div>
                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Type <strong>{{ $deleteModalInvoiceNo }}</strong> to confirm</label>
                            <input type="text" wire:model="deleteConfirmInvoice" placeholder="{{ $deleteModalInvoiceNo }}" class="erp-stk-input" />
                        </div>
                        @if ($deleteModalError)
                            <p style="margin:6px 0 0;font-size:0.82rem;font-weight:600;color:#b91c1c;">{{ $deleteModalError }}</p>
                        @endif
                    </div>
                    <div class="erp-stk-modal-foot">
                        <button type="button" wire:click="closeDeleteOrder" class="erp-stk-btn-secondary">Cancel</button>
                        <button type="button" wire:click="confirmDeleteOrder" wire:loading.attr="disabled" class="erp-stk-btn-primary" style="background:#b91c1c;">
                            Delete Order
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
