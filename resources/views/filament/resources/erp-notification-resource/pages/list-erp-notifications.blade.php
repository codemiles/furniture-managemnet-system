@php
    $counts = $this->getCounts();
    $sections = $this->getNotificationSections();
    $newItems = $sections['newItems'];
    $earlierGroups = $sections['earlierGroups'];
    $ordersById = $sections['ordersById'];
    $hasMore = $sections['hasMore'];
    $isEmpty = $sections['isEmpty'];
@endphp

<x-filament-panels::page class="erp-notifications-page">
    <div
        class="erp-notif-shell"
        x-data="{ openMenuId: null }"
        x-on:keydown.escape.window="openMenuId = null"
        x-on:erp-unread-count-updated.window="
            const count = Number($event.detail?.count ?? 0);
            const displayText = count > 99 ? '99+' : (count > 0 ? String(count) : '');
            const mobileBadge = document.getElementById('erp-mobile-menu-badge');
            if (mobileBadge) {
                if (count > 0) {
                    mobileBadge.textContent = displayText;
                    mobileBadge.style.display = 'inline-flex';
                } else {
                    mobileBadge.style.display = 'none';
                }
            }
            document.querySelectorAll('a[href*=\'/erp-notifications\'] .fi-badge, a[href*=\'/erp-notifications\'] .erp-live-nav-badge').forEach((el) => {
                if (count > 0) {
                    el.textContent = displayText;
                    el.style.display = '';
                } else {
                    el.style.display = 'none';
                }
            });
            if (count === 0 && 'clearAppBadge' in navigator) {
                navigator.clearAppBadge().catch(() => {});
            } else if (count > 0 && 'setAppBadge' in navigator) {
                navigator.setAppBadge(count).catch(() => {});
            }
        "
    >
        {{-- Header: "Notifications" left | "X new" + "Mark all read" OR "All caught up ✓" right --}}
        <div class="erp-notif-header">
            <h1 class="erp-notif-title">Notifications</h1>

            <div class="erp-notif-header-right">
                @if ($counts['unread'] > 0)
                    <span class="erp-notif-new-pill">{{ $counts['unread'] }} new</span>
                    <button
                        type="button"
                        wire:click="markAllRead"
                        wire:loading.attr="disabled"
                        class="erp-notif-mark-all-btn"
                    >
                        Mark all read
                    </button>
                @else
                    <span class="erp-notif-caught-up">All caught up &#10003;</span>
                @endif
            </div>
        </div>

        {{-- Chips: All / Unread with counts --}}
        <div class="erp-notif-chips" role="tablist" aria-label="Notification filter">
            <button
                type="button"
                role="tab"
                aria-selected="{{ $filterTab === 'all' ? 'true' : 'false' }}"
                wire:click="setFilterTab('all')"
                class="erp-notif-chip {{ $filterTab === 'all' ? 'is-active' : '' }}"
            >
                <span>All</span>
                <span class="erp-notif-chip-count">{{ $counts['all'] }}</span>
            </button>

            <button
                type="button"
                role="tab"
                aria-selected="{{ $filterTab === 'unread' ? 'true' : 'false' }}"
                wire:click="setFilterTab('unread')"
                class="erp-notif-chip {{ $filterTab === 'unread' ? 'is-active' : '' }}"
            >
                <span>Unread</span>
                <span class="erp-notif-chip-count">{{ $counts['unread'] }}</span>
            </button>
        </div>

        @if ($isEmpty)
            <div class="erp-notif-empty">
                <div class="erp-notif-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                    </svg>
                </div>
                <p class="erp-notif-empty-title">You're all caught up</p>
            </div>
        @else
            <div class="erp-notif-groups">
                {{-- 1. NEW Section (All Unread, newest first) --}}
                @if ($newItems->isNotEmpty())
                    <section class="erp-notif-group" wire:key="notif-section-new">
                        <h2 class="erp-notif-group-heading is-new">NEW</h2>

                        <div class="erp-notif-list" role="list">
                            @foreach ($newItems as $item)
                                @php
                                    $view = $this->presentNotification($item, $ordersById);
                                    $fresh = $this->isFreshArrival($item);
                                @endphp
                                <div
                                    class="erp-notif-row is-unread erp-notif-row-unread {{ $fresh ? 'is-just-arrived' : '' }}"
                                    role="listitem"
                                    wire:key="{{ $this->getId() }}.table.records.{{ $item->id }}"
                                >
                                    <button
                                        type="button"
                                        wire:click="openNotification({{ $item->id }})"
                                        class="erp-notif-row-main"
                                    >
                                        <span class="erp-notif-icon" data-tone="{{ $view['tone'] }}" aria-hidden="true">
                                            @switch($view['icon'])
                                                @case('reminder')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                                    @break
                                                @case('approval')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                                    @break
                                                @case('quality')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" /></svg>
                                                    @break
                                                @case('alert')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" /></svg>
                                                    @break
                                                @case('production')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17 17.25 21A2.652 2.652 0 0 0 21 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 1 1-3.586-3.586l6.837-5.63" /></svg>
                                                    @break
                                                @case('delivery')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" /></svg>
                                                    @break
                                                @case('payment')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
                                                    @break
                                                @case('stock')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
                                                    @break
                                                @case('system')
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z" /></svg>
                                                    @break
                                                @default
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z" /></svg>
                                            @endswitch
                                        </span>

                                        <span class="erp-notif-body">
                                            <span class="erp-notif-row-title">{{ $view['title'] }}</span>
                                            @if ($view['line1'])
                                                <span class="erp-notif-row-line1">{{ $view['line1'] }}</span>
                                            @endif
                                            @if ($view['line2'])
                                                <span class="erp-notif-row-msg">{{ $view['line2'] }}</span>
                                            @endif
                                            @if ($view['line3'])
                                                <span class="erp-notif-row-line3">{{ $view['line3'] }}</span>
                                            @endif
                                            @if ($view['fallback'])
                                                <span class="erp-notif-row-msg">{{ $view['fallback'] }}</span>
                                            @endif
                                        </span>

                                        <span class="erp-notif-time-wrap">
                                            <span class="erp-notif-time">{{ $this->formatRelativeTime($item) }}</span>
                                            <span class="erp-notif-unread-dot" aria-label="Unread"></span>
                                        </span>
                                    </button>

                                    {{-- Desktop hover quick-action: Mark as read --}}
                                    <button
                                        type="button"
                                        wire:click.stop="toggleRead({{ $item->id }})"
                                        class="erp-notif-hover-toggle"
                                        title="Mark as read"
                                        aria-label="Mark as read"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                        </svg>
                                    </button>

                                    {{-- Phone/Tablet ⋮ menu --}}
                                    <div class="erp-notif-kebab-wrap" x-on:click.outside="if (openMenuId === {{ $item->id }}) openMenuId = null">
                                        <button
                                            type="button"
                                            class="erp-notif-kebab-btn"
                                            x-on:click.stop="openMenuId = openMenuId === {{ $item->id }} ? null : {{ $item->id }}"
                                            aria-label="Notification actions"
                                        >
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                            </svg>
                                        </button>
                                        <div
                                            x-show="openMenuId === {{ $item->id }}"
                                            x-cloak
                                            x-transition.opacity.duration.100ms
                                            class="erp-notif-dropdown"
                                            role="menu"
                                        >
                                            <button
                                                type="button"
                                                role="menuitem"
                                                wire:click.stop="toggleRead({{ $item->id }})"
                                                x-on:click="openMenuId = null"
                                                class="erp-notif-dropdown-item"
                                            >
                                                Mark as read
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- 2. EARLIER Section (Read items, grouped Today / Yesterday / Older) --}}
                @if (count($earlierGroups) > 0)
                    <section class="erp-notif-earlier-block" wire:key="notif-section-earlier">
                        <h2 class="erp-notif-group-heading">EARLIER</h2>

                        @foreach ($earlierGroups as $subLabel => $groupItems)
                            <div class="erp-notif-subgroup" wire:key="notif-sub-{{ $subLabel }}">
                                <h3 class="erp-notif-sub-heading">{{ $subLabel }}</h3>

                                <div class="erp-notif-list" role="list">
                                    @foreach ($groupItems as $item)
                                        @php
                                            $view = $this->presentNotification($item, $ordersById);
                                        @endphp
                                        <div
                                            class="erp-notif-row is-read erp-notif-row-read"
                                            role="listitem"
                                            wire:key="{{ $this->getId() }}.table.records.{{ $item->id }}"
                                        >
                                            <button
                                                type="button"
                                                wire:click="openNotification({{ $item->id }})"
                                                class="erp-notif-row-main"
                                            >
                                                <span class="erp-notif-icon is-muted-icon" data-tone="{{ $view['tone'] }}" aria-hidden="true">
                                                    @switch($view['icon'])
                                                        @case('reminder')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                                            @break
                                                        @case('approval')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                                            @break
                                                        @case('quality')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" /></svg>
                                                            @break
                                                        @case('alert')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" /></svg>
                                                            @break
                                                        @case('production')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17 17.25 21A2.652 2.652 0 0 0 21 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 1 1-3.586-3.586l6.837-5.63" /></svg>
                                                            @break
                                                        @case('delivery')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" /></svg>
                                                            @break
                                                        @case('payment')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
                                                            @break
                                                        @case('stock')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
                                                            @break
                                                        @case('system')
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z" /></svg>
                                                            @break
                                                        @default
                                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z" /></svg>
                                                    @endswitch
                                                </span>

                                                <span class="erp-notif-body">
                                                    <span class="erp-notif-row-title">{{ $view['title'] }}</span>
                                                    @if ($view['line1'])
                                                        <span class="erp-notif-row-line1">{{ $view['line1'] }}</span>
                                                    @endif
                                                    @if ($view['line2'])
                                                        <span class="erp-notif-row-msg">{{ $view['line2'] }}</span>
                                                    @endif
                                                    @if ($view['line3'])
                                                        <span class="erp-notif-row-line3">{{ $view['line3'] }}</span>
                                                    @endif
                                                    @if ($view['fallback'])
                                                        <span class="erp-notif-row-msg">{{ $view['fallback'] }}</span>
                                                    @endif
                                                </span>

                                                <span class="erp-notif-time-wrap">
                                                    <span class="erp-notif-time">{{ $this->formatRelativeTime($item) }}</span>
                                                </span>
                                            </button>

                                            {{-- Desktop hover quick-action: Mark as unread --}}
                                            <button
                                                type="button"
                                                wire:click.stop="toggleRead({{ $item->id }})"
                                                class="erp-notif-hover-toggle"
                                                title="Mark as unread"
                                                aria-label="Mark as unread"
                                            >
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75" />
                                                </svg>
                                            </button>

                                            {{-- Phone/Tablet ⋮ menu --}}
                                            <div class="erp-notif-kebab-wrap" x-on:click.outside="if (openMenuId === {{ $item->id }}) openMenuId = null">
                                                <button
                                                    type="button"
                                                    class="erp-notif-kebab-btn"
                                                    x-on:click.stop="openMenuId = openMenuId === {{ $item->id }} ? null : {{ $item->id }}"
                                                    aria-label="Notification actions"
                                                >
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                                    </svg>
                                                </button>
                                                <div
                                                    x-show="openMenuId === {{ $item->id }}"
                                                    x-cloak
                                                    x-transition.opacity.duration.100ms
                                                    class="erp-notif-dropdown"
                                                    role="menu"
                                                >
                                                    <button
                                                        type="button"
                                                        role="menuitem"
                                                        wire:click.stop="toggleRead({{ $item->id }})"
                                                        x-on:click="openMenuId = null"
                                                        class="erp-notif-dropdown-item"
                                                    >
                                                        Mark as unread
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </section>
                @endif
            </div>

            {{-- Load more (20 at a time, no Per page dropdown) --}}
            @if ($hasMore)
                <div class="erp-notif-load-more-wrap">
                    <button
                        type="button"
                        wire:click="loadMore"
                        wire:loading.attr="disabled"
                        class="erp-notif-load-more-btn"
                    >
                        Load more
                    </button>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
