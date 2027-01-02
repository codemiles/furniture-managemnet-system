@php
    $canCreate = $this->canCreateCustomer();
    $canSeeMoney = $this->canSeeMoney();
    $counts = $this->getQuickFilterCounts();
    $customers = $this->getCustomers();
    $hasSearchOrFilter = $this->hasActiveSearchOrFilter();
    $createUrl = \App\Filament\Resources\CustomerResource::getUrl('create');

    $sortOptions = [
        'newest' => 'Newest',
        'name_asc' => 'Name A–Z',
        'most_orders' => 'Most orders',
    ];
    if ($canSeeMoney) {
        $sortOptions['highest_due'] = 'Highest due';
    }

    $chipList = [
        ['key' => 'all', 'label' => 'All', 'count' => $counts['all']],
    ];
    if ($canSeeMoney) {
        $chipList[] = ['key' => 'has_due', 'label' => 'Has due', 'count' => $counts['has_due']];
    }
    $chipList[] = ['key' => 'recent', 'label' => 'Recent', 'count' => $counts['recent']];
    $chipList[] = ['key' => 'no_orders', 'label' => 'No orders yet', 'count' => $counts['no_orders']];
@endphp

<x-filament-panels::page class="erp-customers-page">
    <div
        class="erp-cust-shell"
        x-data="{ sortOpen: false, openMenuId: null }"
        x-on:keydown.escape.window="sortOpen = false; openMenuId = null"
    >
        {{-- 1. Single-row Header ("Customers" left, "+ New" phone / "+ New Customer" tablet+desktop right) --}}
        <div class="erp-cust-header">
            <h1 class="erp-cust-title">Customers</h1>

            @if ($canCreate)
                <a href="{{ $createUrl }}" class="erp-cust-new-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span class="erp-cust-new-label-phone">New</span>
                    <span class="erp-cust-new-label-wide">New Customer</span>
                </a>
            @endif
        </div>

        {{-- 2. Single-row Toolbar (Full-width search + sort button) --}}
        <div class="erp-cust-toolbar">
            <div class="erp-cust-search-wrap">
                <svg class="erp-cust-search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Search name, phone or ID"
                    aria-label="Search name, phone or ID"
                    class="erp-cust-search-input"
                >
                @if (trim($search) !== '')
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="erp-cust-search-clear"
                        aria-label="Clear search"
                    >&times;</button>
                @endif
            </div>

            <div class="erp-cust-sort-wrap" x-on:click.outside="sortOpen = false">
                <button
                    type="button"
                    class="erp-cust-sort-btn"
                    x-on:click="sortOpen = !sortOpen"
                    :aria-expanded="sortOpen.toString()"
                    aria-label="Sort customers: {{ $this->getSortLabel() }}"
                    title="Sort: {{ $this->getSortLabel() }}"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
                    </svg>
                    <span class="erp-cust-sort-label-desktop">{{ $this->getSortLabel() }}</span>
                </button>

                <div x-show="sortOpen" x-cloak x-transition.opacity.duration.120ms class="erp-cust-dropdown" role="menu">
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-cust-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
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
        </div>

        {{-- 3. Quick Filter Chips (All / Has due / Recent / No orders yet) --}}
        <div class="erp-cust-chips" role="tablist" aria-label="Filter customers">
            @foreach ($chipList as $chip)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $quickFilter === $chip['key'] ? 'true' : 'false' }}"
                    wire:click="setQuickFilter('{{ $chip['key'] }}')"
                    class="erp-cust-chip {{ $quickFilter === $chip['key'] ? 'is-active' : '' }}"
                >
                    <span>{{ $chip['label'] }}</span>
                    <span class="erp-cust-chip-count">{{ $chip['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 4, 5, 8. Empty State / Mobile+Tablet Rows / Desktop Table --}}
        @if ($customers->count() === 0)
            <div class="erp-cust-empty">
                <div class="erp-cust-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                    </svg>
                </div>
                @if ($hasSearchOrFilter)
                    <p class="erp-cust-empty-title">No customers match your search</p>
                    <button type="button" wire:click="clearFilters" class="erp-cust-empty-btn-secondary">
                        Clear
                    </button>
                @else
                    <p class="erp-cust-empty-title">No customers found</p>
                    @if ($canCreate)
                        <a href="{{ $createUrl }}" class="erp-cust-empty-btn">+ New Customer</a>
                    @endif
                @endif
            </div>
        @else
            {{-- Phone & Tablet (< 1024px): ~72px edge-to-edge rows, Call + WhatsApp buttons only --}}
            <div class="erp-cust-mobile-list" role="list">
                @foreach ($customers as $customer)
                    @php
                        $viewUrl = \App\Filament\Resources\CustomerResource::getUrl('view', ['record' => $customer]);
                        $ordersCount = (int) ($customer->active_orders_count ?? 0);
                        $dueAmount = (float) ($customer->active_orders_due ?? 0);
                        $location = $this->locationText($customer);
                        $telHref = $this->telUrl($customer->primary_phone);
                        $waHref = $this->whatsappUrl($customer->primary_phone);
                    @endphp
                    <div class="erp-cust-row" role="listitem" wire:key="cust-row-{{ $customer->id }}">
                        <a href="{{ $viewUrl }}" class="erp-cust-row-link">
                            <span class="erp-cust-avatar" data-tone="{{ $this->avatarToneFor($customer->id) }}" aria-hidden="true">
                                {{ $this->initialsFor($customer->full_name) }}
                            </span>

                            <span class="erp-cust-row-mid">
                                <span class="erp-cust-row-name" style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <span>{{ $customer->full_name }}</span>
                                    @if ((int) ($customer->edit_count ?? 0) > 0)
                                        <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:999px;font-size:0.66rem;font-weight:700;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;white-space:nowrap;">
                                            Edited {{ $customer->edit_count }}x
                                        </span>
                                    @endif
                                </span>
                                <span class="erp-cust-row-sub">
                                    {{ $customer->customer_code }}@if ($location !== '') &middot; {{ $location }}@endif
                                </span>
                                <span class="erp-cust-row-meta">
                                    @if ($ordersCount === 0)
                                        <span class="is-muted">No orders yet</span>
                                    @elseif ($canSeeMoney && $dueAmount > 0.009)
                                        <span>{{ $ordersCount }} {{ $ordersCount === 1 ? 'order' : 'orders' }}</span>
                                        <span class="erp-cust-dot">&middot;</span>
                                        <span class="is-due">Due {{ $this->formatMoney($dueAmount) }}</span>
                                    @elseif ($canSeeMoney)
                                        <span>{{ $ordersCount }} {{ $ordersCount === 1 ? 'order' : 'orders' }}</span>
                                        <span class="erp-cust-dot">&middot;</span>
                                        <span class="is-paid">All paid &#10003;</span>
                                    @else
                                        <span>{{ $ordersCount }} {{ $ordersCount === 1 ? 'order' : 'orders' }}</span>
                                    @endif
                                </span>
                            </span>
                        </a>

                        <div class="erp-cust-row-actions">
                            @if ($telHref)
                                <a
                                    href="{{ $telHref }}"
                                    class="erp-cust-icon-btn is-call"
                                    aria-label="Call {{ $customer->full_name }}"
                                    title="Call {{ $customer->primary_phone }}"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                    </svg>
                                </a>
                            @endif

                            @if ($waHref)
                                <a
                                    href="{{ $waHref }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="erp-cust-icon-btn is-wa"
                                    aria-label="WhatsApp {{ $customer->full_name }}"
                                    title="WhatsApp {{ $customer->primary_phone }}"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                                    </svg>
                                </a>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table --}}
            <div class="erp-cust-desktop-table-wrap">
                <table class="erp-cust-table">
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Area / District</th>
                            <th class="erp-cust-th-num">Orders</th>
                            @if ($canSeeMoney)
                                <th class="erp-cust-th-num">Total value</th>
                                <th class="erp-cust-th-num">Due</th>
                            @endif
                            <th>Last order date</th>
                            <th class="erp-cust-th-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($customers as $customer)
                            @php
                                $viewUrl = \App\Filament\Resources\CustomerResource::getUrl('view', ['record' => $customer]);
                                $editUrl = \App\Filament\Resources\CustomerResource::getUrl('edit', ['record' => $customer]);
                                $canEdit = $this->canEditCustomer($customer);
                                $ordersCount = (int) ($customer->active_orders_count ?? 0);
                                $totalValue = (float) ($customer->active_orders_total ?? 0);
                                $dueAmount = (float) ($customer->active_orders_due ?? 0);
                                $location = $this->locationText($customer);
                                $telHref = $this->telUrl($customer->primary_phone);
                                $waHref = $this->whatsappUrl($customer->primary_phone);
                            @endphp
                            <tr class="erp-cust-tr" wire:key="cust-tr-{{ $customer->id }}">
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-cust-table-link erp-cust-table-person">
                                        <span class="erp-cust-avatar is-sm" data-tone="{{ $this->avatarToneFor($customer->id) }}" aria-hidden="true">
                                            {{ $this->initialsFor($customer->full_name) }}
                                        </span>
                                        <span class="erp-cust-table-person-text">
                                            <span class="erp-cust-table-name">{{ $customer->full_name }}</span>
                                            <span class="erp-cust-table-code">{{ $customer->customer_code }}</span>
                                        </span>
                                    </a>
                                </td>
                                <td class="erp-cust-td-phone">
                                    <div class="erp-cust-phone-cell">
                                        <span class="erp-cust-phone-num">{{ $customer->primary_phone }}</span>
                                        <span class="erp-cust-phone-icons">
                                            @if ($telHref)
                                                <a href="{{ $telHref }}" class="erp-cust-mini-icon is-call" title="Call {{ $customer->primary_phone }}" aria-label="Call {{ $customer->full_name }}">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                                    </svg>
                                                </a>
                                            @endif
                                            @if ($waHref)
                                                <a href="{{ $waHref }}" target="_blank" rel="noopener noreferrer" class="erp-cust-mini-icon is-wa" title="WhatsApp {{ $customer->primary_phone }}" aria-label="WhatsApp {{ $customer->full_name }}">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                                                    </svg>
                                                </a>
                                            @endif
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-cust-table-link erp-cust-table-muted">
                                        {{ $location !== '' ? $location : 'Not set' }}
                                    </a>
                                </td>
                                <td class="erp-cust-td-num">
                                    <a href="{{ $viewUrl }}" class="erp-cust-table-link is-right">
                                        <span class="erp-cust-count-pill">{{ $ordersCount }}</span>
                                    </a>
                                </td>
                                @if ($canSeeMoney)
                                    <td class="erp-cust-td-num">
                                        <a href="{{ $viewUrl }}" class="erp-cust-table-link is-right erp-cust-money">
                                            {{ $this->formatMoney($totalValue) }}
                                        </a>
                                    </td>
                                    <td class="erp-cust-td-num">
                                        <a href="{{ $viewUrl }}" class="erp-cust-table-link is-right erp-cust-money {{ $dueAmount > 0.009 ? 'is-due' : ($ordersCount > 0 ? 'is-paid' : 'is-muted') }}">
                                            {{ $dueAmount > 0.009 ? $this->formatMoney($dueAmount) : ($ordersCount > 0 ? 'All paid ✓' : '৳ 0') }}
                                        </a>
                                    </td>
                                @endif
                                <td class="erp-cust-td-date">
                                    <a href="{{ $viewUrl }}" class="erp-cust-table-link erp-cust-table-date">
                                        {{ $this->formatLastOrderDate($customer->last_order_at) }}
                                    </a>
                                </td>
                                <td class="erp-cust-td-actions">
                                    <div class="erp-cust-menu-wrap" x-on:click.outside="if (openMenuId === {{ $customer->id }}) openMenuId = null">
                                        <button
                                            type="button"
                                            class="erp-cust-kebab-btn"
                                            x-on:click.stop="openMenuId = openMenuId === {{ $customer->id }} ? null : {{ $customer->id }}"
                                            aria-label="Actions for {{ $customer->full_name }}"
                                        >
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                            </svg>
                                        </button>
                                        <div
                                            x-show="openMenuId === {{ $customer->id }}"
                                            x-cloak
                                            x-transition.opacity.duration.100ms
                                            class="erp-cust-dropdown erp-cust-row-dropdown"
                                            role="menu"
                                        >
                                            <a href="{{ $viewUrl }}" class="erp-cust-dropdown-item" role="menuitem">
                                                <span>View details</span>
                                            </a>
                                            @if ($canEdit)
                                                <a href="{{ $editUrl }}" class="erp-cust-dropdown-item" role="menuitem">
                                                    <span>Edit</span>
                                                </a>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- 7. Compact Pagination (50 per page, hidden when <= 50) --}}
            @if ($customers->hasPages())
                <div class="erp-cust-pagination">
                    <button
                        type="button"
                        wire:click="previousPage"
                        @disabled($customers->onFirstPage())
                        class="erp-cust-page-btn"
                    >
                        Previous
                    </button>
                    <span class="erp-cust-page-info">
                        Page {{ $customers->currentPage() }} of {{ $customers->lastPage() }}
                    </span>
                    <button
                        type="button"
                        wire:click="nextPage"
                        @disabled(! $customers->hasMorePages())
                        class="erp-cust-page-btn"
                    >
                        Next
                    </button>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
