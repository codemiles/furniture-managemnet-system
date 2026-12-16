@php
    $user = auth()->user();
    $routeName = request()->route()?->getName() ?? '';
    $isAuthScreen = str_contains($routeName, 'auth.login') || str_contains($routeName, 'force-password-change');
@endphp

@if ($user && ! $isAuthScreen)
    @php
        $role = $user->role;
        $isDashboard = request()->routeIs('filament.admin.pages.dashboard');
        $isOrders = request()->is('erp/orders*');
        $isProfile = request()->routeIs('filament.admin.auth.profile');

        if ($role === \App\Enums\UserRole::FactoryManager) {
            $centerUrl = \App\Filament\Resources\RawMaterialResource::getUrl('index');
            $centerLabel = 'Materials';
            $centerActive = request()->is('erp/raw-materials*');
            $fourthUrl = \App\Filament\Resources\ErpNotificationResource::getUrl('index');
            $fourthLabel = 'Alerts';
            $fourthActive = request()->is('erp/erp-notifications*');
        } elseif ($role === \App\Enums\UserRole::SuperAdmin) {
            $centerUrl = \App\Filament\Resources\UserResource::getUrl('index');
            $centerLabel = 'Users';
            $centerActive = request()->is('erp/users*');
            $fourthUrl = \App\Filament\Pages\Reports::getUrl();
            $fourthLabel = 'Reports';
            $fourthActive = request()->is('erp/reports*');
        } elseif ($role === \App\Enums\UserRole::Admin) {
            $centerUrl = \App\Filament\Pages\AllInQuery::getUrl();
            $centerLabel = 'Query';
            $centerActive = request()->is('erp/all-in-query*');
            $fourthUrl = \App\Filament\Pages\Reports::getUrl();
            $fourthLabel = 'Reports';
            $fourthActive = request()->is('erp/reports*');
        } else {
            // Sales Manager & Showroom Manager: direct 1-tap New Order + Customers/Catalog
            $centerUrl = \App\Filament\Resources\OrderResource::getUrl('create');
            $centerLabel = 'New Order';
            $centerActive = request()->is('erp/orders/create');
            $fourthUrl = \App\Filament\Resources\CustomerResource::getUrl('index');
            $fourthLabel = 'Customers';
            $fourthActive = request()->is('erp/customers*');
        }
    @endphp

    <script>
        document.body.classList.add('erp-has-mobile-nav');
    </script>

    <nav class="erp-mobile-bottom-nav" aria-label="Mobile Navigation">
        <a href="{{ \App\Filament\Pages\Dashboard::getUrl() }}"
           class="erp-mobile-nav-item {{ $isDashboard ? 'is-active' : '' }}">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 12 8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" />
            </svg>
            <span class="erp-mobile-nav-label">Home</span>
        </a>

        <a href="{{ \App\Filament\Resources\OrderResource::getUrl('index') }}"
           class="erp-mobile-nav-item {{ $isOrders && ! request()->is('erp/orders/create') ? 'is-active' : '' }}">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z" />
            </svg>
            <span class="erp-mobile-nav-label">Orders</span>
        </a>

        <a href="{{ $centerUrl }}"
           class="erp-mobile-nav-item {{ in_array($role, [\App\Enums\UserRole::SalesManager, \App\Enums\UserRole::ShowroomManager], true) ? 'is-primary-action' : ($centerActive ? 'is-active' : '') }}">
            @if (in_array($role, [\App\Enums\UserRole::SalesManager, \App\Enums\UserRole::ShowroomManager], true))
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                </svg>
            @else
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                </svg>
            @endif
            <span class="erp-mobile-nav-label">{{ $centerLabel }}</span>
        </a>

        <a href="{{ $fourthUrl }}"
           class="erp-mobile-nav-item {{ $fourthActive ? 'is-active' : '' }}">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
            </svg>
            <span class="erp-mobile-nav-label">{{ $fourthLabel }}</span>
        </a>

        <button
            type="button"
            x-data
            x-on:click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()"
            class="erp-mobile-nav-item {{ $isProfile ? 'is-active' : '' }}"
            style="position: relative;"
        >
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
            </svg>
            <span id="erp-mobile-menu-badge" class="erp-mobile-menu-badge" style="display:none;"></span>
            <span class="erp-mobile-nav-label">Menu</span>
        </button>
    </nav>

    @include('filament.components.notification-alerts')
@endif
