@php
    $user = auth()->user();
    $roleLabel = $user?->role?->label() ?? 'Staff';
@endphp

@if ($user)
    <div class="erp-sidebar-footer" aria-label="Account summary and sign out">
        <div class="erp-sidebar-footer-user">
            <div class="erp-sidebar-footer-name" title="{{ $user->name }}">{{ $user->name }}</div>
            <div class="erp-sidebar-footer-role">{{ $roleLabel }}</div>
        </div>

        <form method="POST" action="{{ filament()->getLogoutUrl() }}" class="erp-sidebar-footer-form">
            @csrf
            <button type="submit" class="erp-sidebar-footer-signout" title="Sign out">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                </svg>
                <span>Sign out</span>
            </button>
        </form>
    </div>
@endif
