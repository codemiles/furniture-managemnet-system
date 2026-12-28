@php
    $m = $this->modelViewData;
    $showCodeInSub = strcasecmp(trim($m['code']), trim($m['name'])) !== 0;
    $subtitle = collect([$showCodeInSub ? $m['code'] : null, $m['category']])->filter()->implode(' · ');
@endphp

<x-filament-panels::page class="erp-model-view-page">
    <div
        class="erp-mv-shell"
        x-data="{
            menuOpen: false,
            lightboxOpen: false,
        }"
        @keydown.escape.window="menuOpen = false; lightboxOpen = false;"
    >
        {{-- Top Row: Back + Model Name + Code · Category + Status + Actions --}}
        <header class="erp-mv-header">
            <div class="erp-mv-header-left">
                <a href="{{ $m['list_url'] }}" class="erp-mv-back-btn" aria-label="Back to Product Models">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                    </svg>
                </a>

                <div class="erp-mv-title-block">
                    <h1 class="erp-mv-title">{{ $m['name'] }}</h1>
                    <div class="erp-mv-sub-row">
                        @if ($subtitle !== '')
                            <span class="erp-mv-subtitle">{{ $subtitle }}</span>
                        @endif
                        <span class="erp-mv-status-pill {{ $m['is_active'] ? 'is-active' : 'is-archived' }}">
                            {{ $m['is_active'] ? 'Active' : 'Archived' }}
                        </span>
                    </div>
                </div>
            </div>

            @if ($m['can_update'])
                <div class="erp-mv-header-actions">
                    <a href="{{ $m['edit_url'] }}" class="erp-mv-edit-btn">Edit</a>

                    <div class="erp-mv-menu-wrap" @click.outside="menuOpen = false">
                        <button
                            type="button"
                            class="erp-mv-more-btn"
                            aria-label="More options"
                            :aria-expanded="menuOpen.toString()"
                            @click="menuOpen = !menuOpen"
                        >
                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path d="M10 3a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM10 8.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM11.5 15.5a1.5 1.5 0 1 0-3 0 1.5 1.5 0 0 0 3 0Z" />
                            </svg>
                        </button>

                        <div x-show="menuOpen" x-cloak class="erp-mv-dropdown" role="menu">
                            <button
                                type="button"
                                class="erp-mv-dropdown-item"
                                role="menuitem"
                                wire:click="toggleArchive"
                                @click="menuOpen = false"
                            >
                                {{ $m['is_active'] ? 'Archive model' : 'Activate model' }}
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        </header>

        {{-- Two-Column Desktop / Stacked Phone Layout --}}
        <div class="erp-mv-grid">
            {{-- Left (~40% desktop, full-width top on phone): 4:3 Rounded Image --}}
            <div class="erp-mv-media-col">
                @if ($m['thumb_url'])
                    <button
                        type="button"
                        class="erp-mv-photo-frame"
                        @click="lightboxOpen = true"
                        aria-label="View full size image"
                    >
                        <img
                            src="{{ $m['thumb_url'] }}"
                            alt="{{ $m['name'] }}"
                            class="erp-mv-photo"
                            loading="eager"
                        />
                        <span class="erp-mv-zoom-hint" aria-hidden="true">Tap to view</span>
                    </button>
                @else
                    <div class="erp-mv-photo-placeholder" aria-label="No product image">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                        </svg>
                        <span>No photo</span>
                    </div>
                @endif
            </div>

            {{-- Right (~60% desktop): Price + Clean Details List + Primary CTA --}}
            <div class="erp-mv-info-col">
                @if ($m['show_price'])
                    <div class="erp-mv-price-card">
                        <span class="erp-mv-price-label">Standard price</span>
                        <span class="erp-mv-price-val erp-money">{{ $m['price_formatted'] }}</span>
                    </div>
                @endif

                <div class="erp-mv-details-card">
                    @foreach ($m['details'] as $row)
                        <div class="erp-mv-detail-row">
                            <span class="erp-mv-detail-label">{{ $row['label'] }}</span>
                            <span class="erp-mv-detail-val">{{ $row['value'] }}</span>
                        </div>
                    @endforeach
                </div>

                @if ($m['can_create_order'])
                    <div class="erp-mv-cta-wrap">
                        <a href="{{ $m['new_order_url'] }}" class="erp-mv-primary-btn">
                            + New Order with this model
                        </a>
                    </div>
                @endif
            </div>
        </div>

        {{-- Full-size Image Lightbox --}}
        @if ($m['full_url'])
            <div
                x-show="lightboxOpen"
                x-cloak
                class="erp-mv-lightbox"
                @click.self="lightboxOpen = false"
                role="dialog"
                aria-modal="true"
                aria-label="{{ $m['name'] }} full image"
            >
                <button type="button" class="erp-mv-lightbox-close" @click="lightboxOpen = false" aria-label="Close image">✕</button>
                <img src="{{ $m['full_url'] }}" alt="{{ $m['name'] }}" class="erp-mv-lightbox-img" />
            </div>
        @endif
    </div>
</x-filament-panels::page>
