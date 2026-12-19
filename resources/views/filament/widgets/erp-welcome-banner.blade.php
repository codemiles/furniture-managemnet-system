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
                    <img src="{{ $avatarSrc }}" alt="{{ $displayName }}" width="48" height="48" loading="lazy" class="erp-welcome-avatar">
                @else
                    <div class="erp-welcome-initials">
                        {{ $initials }}
                    </div>
                @endif
            </div>
            <div class="erp-welcome-meta">
                <div class="erp-welcome-badges">
                    <span class="erp-welcome-role-badge">{{ $roleLabel }}</span>
                    <span class="erp-welcome-date">{{ $todayDhaka }}</span>
                </div>
                <h2 class="erp-welcome-name">Welcome back, {{ $displayName }}</h2>
            </div>
        </div>

        <div class="erp-welcome-actions erp-welcome-actions-desktop">
            <a href="{{ $primaryUrl }}" class="erp-welcome-btn-primary">
                {{ $primaryLabel }}
            </a>
            <a href="{{ $secondaryUrl }}" class="erp-welcome-btn-secondary">
                {{ $secondaryLabel }}
            </a>
        </div>

        <div class="erp-welcome-actions erp-welcome-actions-phone">
            <a href="{{ $phoneActionUrl }}" class="erp-welcome-btn-secondary">
                {{ $phoneActionLabel }}
            </a>
        </div>
    </div>
</x-filament-widgets::widget>
