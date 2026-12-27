@php
    $user = auth()->user();
    $routeName = request()->route()?->getName() ?? '';
    $isAuthScreen = str_contains($routeName, 'auth.login') || str_contains($routeName, 'force-password-change');
    $hideBottomNav = request()->routeIs('filament.admin.resources.orders.create')
        || request()->routeIs('filament.admin.resources.orders.edit')
        || request()->routeIs('filament.admin.resources.orders.view');
@endphp

@if ($user && ! $isAuthScreen)
    @php
        $role = $user->role;
        $isDashboard = request()->routeIs('filament.admin.pages.dashboard') || request()->is('erp');
        $isOrders = request()->is('erp/orders*') && ! request()->is('erp/orders/create');
        $initialUnread = (int) (\App\Filament\Resources\ErpNotificationResource::getNavigationBadge() ?? 0);
        $mobileBadgeText = $initialUnread > 9 ? '9+' : ($initialUnread > 0 ? (string) $initialUnread : '');
        $isPlusCenter = in_array($role, [\App\Enums\UserRole::SalesManager, \App\Enums\UserRole::ShowroomManager], true);
        $ordersLabel = $role === \App\Enums\UserRole::FactoryManager ? 'Jobs' : 'Orders';
        $badgeOnFourth = false;

        if ($role === \App\Enums\UserRole::FactoryManager) {
            $centerUrl = \App\Filament\Resources\RawMaterialResource::getUrl('index');
            $centerLabel = 'Stock';
            $centerIcon = 'cube';
            $centerActive = request()->is('erp/raw-materials*');
            $fourthUrl = \App\Filament\Resources\ErpNotificationResource::getUrl('index');
            $fourthLabel = 'Alerts';
            $fourthIcon = 'bell';
            $fourthActive = request()->is('erp/erp-notifications*');
            $badgeOnFourth = true;
        } elseif ($role === \App\Enums\UserRole::SuperAdmin) {
            $centerUrl = \App\Filament\Resources\UserResource::getUrl('index');
            $centerLabel = 'Users';
            $centerIcon = 'users';
            $centerActive = request()->is('erp/users*');
            $fourthUrl = \App\Filament\Pages\Reports::getUrl();
            $fourthLabel = 'Reports';
            $fourthIcon = 'chart';
            $fourthActive = request()->is('erp/reports*');
        } elseif ($role === \App\Enums\UserRole::Admin) {
            $centerUrl = \App\Filament\Pages\AllInQuery::getUrl();
            $centerLabel = 'Query';
            $centerIcon = 'search';
            $centerActive = request()->is('erp/all-in-query*');
            $fourthUrl = \App\Filament\Pages\Reports::getUrl();
            $fourthLabel = 'Reports';
            $fourthIcon = 'chart';
            $fourthActive = request()->is('erp/reports*');
        } else {
            // Sales Manager & Showroom Manager: direct 1-tap New Order + Customers
            $centerUrl = \App\Filament\Resources\OrderResource::getUrl('create');
            $centerLabel = 'New';
            $centerIcon = 'plus';
            $centerActive = request()->is('erp/orders/create');
            $fourthUrl = \App\Filament\Resources\CustomerResource::getUrl('index');
            $fourthLabel = 'Customers';
            $fourthIcon = 'users';
            $fourthActive = request()->is('erp/customers*');
        }

        $isMoreActive = ! $isDashboard && ! $isOrders && ! $centerActive && ! $fourthActive;
    @endphp

    <script>
        @if (! $hideBottomNav)
            document.body.classList.add('erp-has-mobile-nav');
        @else
            document.body.classList.remove('erp-has-mobile-nav');
        @endif
        (function () {
            function syncSidebarState() {
                if (!window.Alpine || typeof window.Alpine.store !== 'function') {
                    return;
                }
                var sb = window.Alpine.store('sidebar');
                if (!sb) {
                    return;
                }
                if (window.innerWidth < 1024) {
                    if (sb.isOpen && typeof sb.close === 'function') {
                        sb.close();
                    }
                } else if (window.innerWidth >= 1280) {
                    // Open sidebar with labels by default on >= 1280px unless explicitly collapsed on desktop
                    if (sessionStorage.getItem('erpDesktopSidebarCollapsed') !== '1' && !sb.isOpen && typeof sb.open === 'function') {
                        sb.open();
                    }
                }
            }

            function attachSidebarEnhancements() {
                // Ensure every sidebar button has a native hover tooltip (data-erp-tooltip & title) when collapsed
                document.querySelectorAll('.fi-sidebar-item-button').forEach(function (btn) {
                    var labelEl = btn.querySelector('.fi-sidebar-item-label');
                    if (labelEl) {
                        var text = (labelEl.textContent || '').trim();
                        if (text) {
                            btn.setAttribute('data-erp-tooltip', text);
                            if (!btn.getAttribute('title')) {
                                btn.setAttribute('title', text);
                            }
                        }
                    }
                });

                // Track manual desktop collapse toggle
                var collapseBtn = document.querySelector('.fi-sidebar-close-collapse-sidebar-btn, .fi-sidebar-open-collapse-sidebar-btn');
                if (collapseBtn && !collapseBtn.dataset.erpTracked) {
                    collapseBtn.dataset.erpTracked = '1';
                    collapseBtn.addEventListener('click', function () {
                        setTimeout(function () {
                            if (window.innerWidth >= 1280 && window.Alpine && window.Alpine.store('sidebar')) {
                                sessionStorage.setItem('erpDesktopSidebarCollapsed', window.Alpine.store('sidebar').isOpen ? '0' : '1');
                            }
                        }, 50);
                    });
                }
            }

            // Hide bottom nav smoothly while keyboard / text input is focused on phone (< 640px)
            if (!window.__erpKeyboardNavBound) {
                window.__erpKeyboardNavBound = true;
                var kbTimer = null;

                function isTextInputEl(el) {
                    if (!el || el.nodeType !== 1) return false;
                    var tag = el.tagName;
                    if (tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable) return true;
                    if (tag === 'INPUT') {
                        var type = (el.getAttribute('type') || 'text').toLowerCase();
                        return ['checkbox', 'radio', 'button', 'submit', 'reset', 'hidden', 'file', 'range', 'color'].indexOf(type) === -1;
                    }
                    return false;
                }

                document.addEventListener('focusin', function (ev) {
                    if (window.innerWidth >= 640) return;
                    if (isTextInputEl(ev.target)) {
                        if (kbTimer) {
                            clearTimeout(kbTimer);
                            kbTimer = null;
                        }
                        document.body.classList.add('erp-keyboard-open');
                    }
                }, true);

                document.addEventListener('focusout', function () {
                    if (kbTimer) clearTimeout(kbTimer);
                    kbTimer = setTimeout(function () {
                        if (!isTextInputEl(document.activeElement)) {
                            document.body.classList.remove('erp-keyboard-open');
                        }
                    }, 120);
                }, true);

                // Track visualViewport height so mobile select dropdowns stay scrollable above the keyboard
                if (window.visualViewport) {
                    var syncVvh = function () {
                        document.documentElement.style.setProperty('--erp-vvh', Math.round(window.visualViewport.height) + 'px');
                    };
                    syncVvh();
                    window.visualViewport.addEventListener('resize', syncVvh);
                }

                // On touch devices, do not auto-focus Choices.js search input when there are fewer than ~10 options
                var lastTappedEl = null;
                document.addEventListener('pointerdown', function (ev) {
                    lastTappedEl = ev.target;
                }, true);

                document.addEventListener('focusin', function (ev) {
                    var target = ev.target;
                    if (!target || !target.classList || !target.classList.contains('choices__input--cloned')) return;
                    if (!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) return;
                    if (lastTappedEl === target) return;

                    var choicesRoot = target.closest('.choices');
                    if (!choicesRoot) return;
                    var optionCount = choicesRoot.querySelectorAll('.choices__list--dropdown .choices__item--choice').length;
                    if (optionCount > 0 && optionCount <= 10) {
                        target.blur();
                    }
                }, true);
            }

            document.addEventListener('alpine:initialized', function () {
                syncSidebarState();
                attachSidebarEnhancements();
            });
            document.addEventListener('livewire:init', function () {
                if (window.Livewire && typeof window.Livewire.hook === 'function') {
                    window.Livewire.hook('request', function (ctx) {
                        if (ctx && typeof ctx.fail === 'function') {
                            ctx.fail(function (f) {
                                if (f && f.status === 419) {
                                    if (typeof f.preventDefault === 'function') f.preventDefault();
                                    window.location.reload();
                                }
                            });
                        }
                    });
                }
            });
            document.addEventListener('livewire:navigated', function () {
                document.body.classList.remove('erp-keyboard-open');
                syncSidebarState();
                attachSidebarEnhancements();
            });
            window.addEventListener('DOMContentLoaded', function () {
                setTimeout(function () {
                    syncSidebarState();
                    attachSidebarEnhancements();
                }, 0);
            });
        })();
    </script>

    @if (! $hideBottomNav)
        <nav class="erp-mobile-bottom-nav" aria-label="Mobile Navigation">
            <a href="{{ \App\Filament\Pages\Dashboard::getUrl() }}"
               class="erp-mobile-nav-item {{ $isDashboard ? 'is-active' : '' }}"
               aria-current="{{ $isDashboard ? 'page' : 'false' }}">
                <span class="erp-mobile-nav-icon-wrap">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 12 8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" />
                    </svg>
                </span>
                <span class="erp-mobile-nav-label">Home</span>
            </a>

            <a href="{{ \App\Filament\Resources\OrderResource::getUrl('index') }}"
               class="erp-mobile-nav-item {{ $isOrders ? 'is-active' : '' }}"
               aria-current="{{ $isOrders ? 'page' : 'false' }}">
                <span class="erp-mobile-nav-icon-wrap">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z" />
                    </svg>
                </span>
                <span class="erp-mobile-nav-label">{{ $ordersLabel }}</span>
            </a>

            <a href="{{ $centerUrl }}"
               class="erp-mobile-nav-item {{ $isPlusCenter ? 'is-center-plus' : '' }} {{ $centerActive ? 'is-active' : '' }}"
               aria-current="{{ $centerActive ? 'page' : 'false' }}">
                @if ($isPlusCenter)
                    <span class="erp-mobile-nav-plus-fab" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.4" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                    </span>
                @else
                    <span class="erp-mobile-nav-icon-wrap">
                        @if ($centerIcon === 'users')
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                            </svg>
                        @elseif ($centerIcon === 'search')
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                            </svg>
                        @else
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />
                            </svg>
                        @endif
                    </span>
                @endif
                <span class="erp-mobile-nav-label">{{ $centerLabel }}</span>
            </a>

            <a href="{{ $fourthUrl }}"
               class="erp-mobile-nav-item {{ $fourthActive ? 'is-active' : '' }}"
               aria-current="{{ $fourthActive ? 'page' : 'false' }}">
                <span class="erp-mobile-nav-icon-wrap">
                    @if ($fourthIcon === 'bell')
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                        </svg>
                    @elseif ($fourthIcon === 'chart')
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                        </svg>
                    @else
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                        </svg>
                    @endif
                    @if ($badgeOnFourth)
                        <span id="erp-mobile-menu-badge" class="erp-mobile-menu-badge" style="{{ $initialUnread > 0 ? 'display:inline-flex;' : 'display:none;' }}">{{ $mobileBadgeText }}</span>
                    @endif
                </span>
                <span class="erp-mobile-nav-label">{{ $fourthLabel }}</span>
            </a>

            <button
                type="button"
                x-data
                x-on:click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()"
                class="erp-mobile-nav-item {{ $isMoreActive ? 'is-active' : '' }}"
                aria-label="More menu"
            >
                <span class="erp-mobile-nav-icon-wrap">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                    </svg>
                    @if (! $badgeOnFourth)
                        <span id="erp-mobile-menu-badge" class="erp-mobile-menu-badge" style="{{ $initialUnread > 0 ? 'display:inline-flex;' : 'display:none;' }}">{{ $mobileBadgeText }}</span>
                    @endif
                </span>
                <span class="erp-mobile-nav-label">More</span>
            </button>
        </nav>
    @endif

    @include('filament.components.notification-alerts')
@endif
