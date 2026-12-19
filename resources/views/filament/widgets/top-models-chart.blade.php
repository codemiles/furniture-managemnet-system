@php
    use Filament\Support\Facades\FilamentView;

    $color = $this->getColor();
    $heading = $this->getHeading();
    $description = $this->getDescription();
    $filters = $this->getFilters();
    $rankedModels = $this->getRankedModels();
@endphp

<x-filament-widgets::widget class="fi-wi-chart erp-top-models-widget">
    <x-filament::section :description="$description" :heading="$heading">
        @if ($filters)
            <x-slot name="headerEnd">
                <x-filament::input.wrapper
                    inline-prefix
                    wire:target="filter"
                    class="w-max sm:-my-2"
                >
                    <x-filament::input.select
                        inline-prefix
                        wire:model.live="filter"
                    >
                        @foreach ($filters as $value => $label)
                            <option value="{{ $value }}">
                                {{ $label }}
                            </option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </x-slot>
        @endif

        {{-- Desktop / Tablet: Chart.js bar chart --}}
        <div class="erp-top-models-chart-desktop">
            <div
                @if ($pollingInterval = $this->getPollingInterval())
                    wire:poll.{{ $pollingInterval }}="updateChartData"
                @endif
            >
                <div
                    @if (FilamentView::hasSpaMode())
                        x-load="visible"
                    @else
                        x-load
                    @endif
                    x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
                    wire:ignore
                    x-data="chart({
                        cachedData: @js($this->getCachedData()),
                        options: @js($this->getOptions()),
                        type: @js($this->getType()),
                    })"
                    @class([
                        match ($color) {
                            'gray' => null,
                            default => 'fi-color-custom',
                        },
                        is_string($color) ? "fi-color-{$color}" : null,
                    ])
                >
                    <canvas
                        x-ref="canvas"
                        @if ($maxHeight = $this->getMaxHeight())
                            style="max-height: {{ $maxHeight }}"
                        @endif
                    ></canvas>

                    <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
                    <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
                    <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
                    <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
                </div>
            </div>
        </div>

        {{-- Phone (< 640px): lightweight ranked list (model name — pcs — ৳ amount) --}}
        <div class="erp-top-models-list-phone">
            @if (count($rankedModels) === 0)
                <p class="erp-top-models-empty">No ordered models in this period.</p>
            @else
                <ol class="erp-ranked-list">
                    @foreach ($rankedModels as $idx => $row)
                        <li class="erp-ranked-row">
                            <span class="erp-ranked-num">{{ $idx + 1 }}</span>
                            <div class="erp-ranked-info">
                                <span class="erp-ranked-name">{{ $row['model_code'] }}</span>
                                <span class="erp-ranked-units">{{ $row['units'] }} pcs</span>
                            </div>
                            <span class="erp-ranked-amount">{{ $row['formatted_bdt'] }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
