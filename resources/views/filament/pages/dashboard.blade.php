@php
    $showDateFilter = $this->showsDateFilter();
    $activePreset = (string) ($this->filters['preset'] ?? 'this_month');
    $presets = [
        'today' => 'Today',
        'this_week' => 'This Week',
        'this_month' => 'This Month',
    ];

    $allWidgets = $this->getVisibleWidgets();
    $welcomeWidgets = [];
    $otherWidgets = [];

    foreach ($allWidgets as $widgetClass) {
        if ($widgetClass === \App\Filament\Widgets\ErpWelcomeBanner::class) {
            $welcomeWidgets[] = $widgetClass;
        } else {
            $otherWidgets[] = $widgetClass;
        }
    }
@endphp

<x-filament-panels::page class="fi-dashboard-page erp-dashboard-page">
    <div
        class="erp-dash-shell"
        x-data="{ customOpen: false }"
        x-on:keydown.escape.window="customOpen = false"
    >
        {{-- Compact Title Row (Desktop/Tablet: title left + date chips right; Phone: compact title <= 48px) --}}
        <div class="erp-dash-title-row">
            <h1 class="erp-dash-title">{{ $this->getTitle() }}</h1>

            @if ($showDateFilter)
                <div class="erp-dash-chips-desktop" role="group" aria-label="Date filter">
                    @foreach ($presets as $key => $label)
                        <button
                            type="button"
                            wire:click="setDatePreset('{{ $key }}')"
                            class="erp-date-chip {{ $activePreset === $key ? 'is-active' : '' }}"
                        >
                            {{ $label }}
                        </button>
                    @endforeach
                    <button
                        type="button"
                        x-on:click="customOpen = !customOpen"
                        class="erp-date-chip {{ $activePreset === 'custom' ? 'is-active' : '' }}"
                    >
                        Custom
                    </button>
                </div>
            @endif
        </div>

        {{-- 1. Welcome Banner first on page --}}
        @if (count($welcomeWidgets))
            <x-filament-widgets::widgets
                :columns="$this->getColumns()"
                :data="$this->getWidgetData()"
                :widgets="$welcomeWidgets"
            />
        @endif

        {{-- 2. Phone-only horizontal chip bar directly under Welcome Banner (max 40px tall) --}}
        @if ($showDateFilter)
            <div class="erp-dash-chips-phone" role="group" aria-label="Date filter">
                @foreach ($presets as $key => $label)
                    <button
                        type="button"
                        wire:click="setDatePreset('{{ $key }}')"
                        class="erp-date-chip {{ $activePreset === $key ? 'is-active' : '' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
                <button
                    type="button"
                    x-on:click="customOpen = !customOpen"
                    class="erp-date-chip {{ $activePreset === 'custom' ? 'is-active' : '' }}"
                >
                    Custom
                </button>
            </div>
        @endif

        {{-- Custom Date Range Popover --}}
        @if ($showDateFilter)
            <div
                x-show="customOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                class="erp-custom-date-backdrop"
                x-on:click.self="customOpen = false"
            >
                <div class="erp-custom-date-popup">
                    <div class="erp-custom-date-header">
                        <span>Custom Range (Asia/Dhaka)</span>
                        <button type="button" class="erp-custom-date-close" x-on:click="customOpen = false" aria-label="Close">&times;</button>
                    </div>
                    <form wire:submit.prevent="applyCustomDateRange" x-on:submit="customOpen = false" class="erp-custom-date-form">
                        <div class="erp-custom-date-fields">
                            <label class="erp-custom-date-label">
                                <span>From</span>
                                <input type="date" wire:model="customStartDate" class="erp-custom-date-input" required>
                            </label>
                            <label class="erp-custom-date-label">
                                <span>To</span>
                                <input type="date" wire:model="customEndDate" class="erp-custom-date-input" required>
                            </label>
                        </div>
                        <div class="erp-custom-date-actions">
                            <button type="button" class="erp-custom-btn-cancel" x-on:click="customOpen = false">Cancel</button>
                            <button type="submit" class="erp-custom-btn-apply">Apply</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        {{-- 3. Remaining Dashboard Widgets (KPIs, My Work, Charts) --}}
        <x-filament-widgets::widgets
            :columns="$this->getColumns()"
            :data="$this->getWidgetData()"
            :widgets="$otherWidgets"
        />
    </div>
</x-filament-panels::page>
