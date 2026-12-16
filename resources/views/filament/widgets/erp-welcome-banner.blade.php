<x-filament-widgets::widget class="fi-wi-account">
    <div class="erp-welcome-hero">
        <div class="erp-welcome-left">
            <div class="erp-welcome-avatar-wrap">
                @if ($user?->avatar_url)
                    @php
                        $cleanAvatar = ltrim($user->avatar_url, '/');
                        $thumbAvatar = \App\Services\ImageOptimizationService::thumbnailPathFor($cleanAvatar);
                        $avatarSrc = '/storage/' . (\Illuminate\Support\Facades\Storage::disk('public')->exists($thumbAvatar) ? $thumbAvatar : $cleanAvatar);
                    @endphp
                    <img src="{{ $avatarSrc }}" alt="{{ $user->name }}" width="48" height="48" loading="lazy" class="erp-welcome-avatar">
                @else
                    <div class="erp-welcome-initials">
                        {{ strtoupper(mb_substr($user?->name ?? 'U', 0, 2)) }}
                    </div>
                @endif
            </div>
            <div class="erp-welcome-meta">
                <div class="erp-welcome-badges">
                    <span class="erp-welcome-role-badge">{{ $roleLabel }}</span>
                    <span class="erp-welcome-date">{{ $todayDhaka }}</span>
                </div>
                <h2 class="erp-welcome-name">Welcome back, {{ $user?->name }}</h2>
            </div>
        </div>

        <div class="erp-welcome-actions">
            <a href="{{ $primaryUrl }}" class="erp-welcome-btn-primary">
                {{ $primaryLabel }}
            </a>
            <a href="{{ $secondaryUrl }}" class="erp-welcome-btn-secondary">
                {{ $secondaryLabel }}
            </a>
            <form action="{{ filament()->getLogoutUrl() }}" method="post" style="margin:0;">
                @csrf
                <button type="submit" class="erp-welcome-btn-logout">
                    Sign out
                </button>
            </form>
        </div>
    </div>
</x-filament-widgets::widget>
