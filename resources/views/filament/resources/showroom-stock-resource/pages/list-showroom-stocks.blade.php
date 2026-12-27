@php
    $canAdd = $this->canAddStock();
    $summary = $this->getSummaryAndCounts();
    $stocks = $this->getStocks();
    $hasSearch = $this->hasActiveSearch();
    $addOptions = $this->getAddModelOptions();
    $addPreview = $this->getSelectedAddProductPreview();
    $detailData = $this->getDetailSheetData();

    $sortOptions = [
        'name_asc' => 'Name A–Z',
        'lowest_stock' => 'Lowest stock first',
        'highest_stock' => 'Highest stock first',
        'recently_updated' => 'Recently updated',
    ];

    $chips = [
        ['key' => 'all', 'label' => 'All', 'count' => $summary['models']],
        ['key' => 'in_stock', 'label' => 'In stock', 'count' => $summary['in_stock']],
        ['key' => 'low_stock', 'label' => 'Low stock', 'count' => $summary['low_stock']],
        ['key' => 'out_of_stock', 'label' => 'Out of stock', 'count' => $summary['out_of_stock']],
    ];
@endphp

<x-filament-panels::page class="erp-stock-page">
    <div
        class="erp-stk-shell"
        x-data="{ sortOpen: false, openMenuId: null }"
        x-on:keydown.escape.window="sortOpen = false; openMenuId = null"
    >
        {{-- 1. Single-row Header ("Showroom Stock" left, "+ Add" phone / "+ Add Stock" tablet+desktop right) --}}
        <div class="erp-stk-header">
            <h1 class="erp-stk-title">Showroom Stock</h1>

            @if ($canAdd)
                <button type="button" wire:click="openAddStock()" class="erp-stk-add-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span class="erp-stk-add-label-phone">Add</span>
                    <span class="erp-stk-add-label-wide">Add Stock</span>
                </button>
            @endif
        </div>

        {{-- 2. Summary Strip (3 small stat boxes; "Out of stock" tappable -> filters Out of stock) --}}
        <div class="erp-stk-summary">
            <div class="erp-stk-stat">
                <span class="erp-stk-stat-val">{{ $summary['models'] }}</span>
                <span class="erp-stk-stat-label">{{ $summary['models'] === 1 ? 'model' : 'models' }}</span>
            </div>
            <div class="erp-stk-stat">
                <span class="erp-stk-stat-val">{{ $summary['total_available'] }}</span>
                <span class="erp-stk-stat-label">pcs available</span>
            </div>
            <button
                type="button"
                wire:click="setStatusChip('out_of_stock')"
                class="erp-stk-stat is-danger {{ $statusChip === 'out_of_stock' ? 'is-selected' : '' }}"
            >
                <span class="erp-stk-stat-val">{{ $summary['out_of_stock'] }}</span>
                <span class="erp-stk-stat-label">out of stock</span>
            </button>
        </div>

        {{-- 3. Single-row Toolbar (Full-width search + sort dropdown) --}}
        <div class="erp-stk-toolbar">
            <div class="erp-stk-search-wrap">
                <svg class="erp-stk-search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Search model or code"
                    aria-label="Search model or code"
                    class="erp-stk-search-input"
                >
                @if (trim($search) !== '')
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="erp-stk-search-clear"
                        aria-label="Clear search"
                    >&times;</button>
                @endif
            </div>

            <div class="erp-stk-sort-wrap" x-on:click.outside="sortOpen = false">
                <button
                    type="button"
                    class="erp-stk-sort-btn"
                    x-on:click="sortOpen = !sortOpen"
                    :aria-expanded="sortOpen.toString()"
                    aria-label="Sort stock: {{ $this->getSortLabel() }}"
                    title="Sort: {{ $this->getSortLabel() }}"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
                    </svg>
                    <span class="erp-stk-sort-label-desktop">{{ $this->getSortLabel() }}</span>
                </button>

                <div x-show="sortOpen" x-cloak x-transition.opacity.duration.120ms class="erp-stk-dropdown" role="menu">
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-stk-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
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

        {{-- 4. Status Chips with counts (All / In stock / Low stock / Out of stock) --}}
        <div class="erp-stk-chips" role="tablist" aria-label="Stock status">
            @foreach ($chips as $chip)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $statusChip === $chip['key'] ? 'true' : 'false' }}"
                    wire:click="setStatusChip('{{ $chip['key'] }}')"
                    class="erp-stk-chip {{ $statusChip === $chip['key'] ? 'is-active' : '' }} {{ $chip['key'] === 'out_of_stock' ? 'is-out-chip' : '' }}"
                >
                    <span>{{ $chip['label'] }}</span>
                    <span class="erp-stk-chip-count">{{ $chip['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 5, 7, 9. Empty State / Phone+Tablet Rows / Desktop Table --}}
        @if ($stocks->count() === 0)
            <div class="erp-stk-empty">
                <div class="erp-stk-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 21v-7.5a.75.75 0 0 1 .75-.75h3a.75.75 0 0 1 .75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349M3.75 21V9.349m0 0a3.001 3.001 0 0 0 3.75-.615A2.993 2.993 0 0 0 9.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 0 0 2.25 1.016c.896 0 1.7-.393 2.25-1.015a3.001 3.001 0 0 0 3.75.614m-16.5 0a3.004 3.004 0 0 1-.621-4.72l1.189-1.19A1.5 1.5 0 0 1 5.378 3h13.243a1.5 1.5 0 0 1 1.06.44l1.19 1.189a3 3 0 0 1-.621 4.72M6.75 18h3.75a.75.75 0 0 0 .75-.75V13.5a.75.75 0 0 0-.75-.75H6.75a.75.75 0 0 0-.75.75v3.75c0 .414.336.75.75.75Z" />
                    </svg>
                </div>
                @if ($hasSearch)
                    <p class="erp-stk-empty-title">No models match your search</p>
                    <button type="button" wire:click="clearFilters" class="erp-stk-empty-btn-secondary">Clear</button>
                @else
                    <p class="erp-stk-empty-title">{{ $this->getEmptyChipMessage() }}</p>
                    @if ($statusChip === 'all' && $canAdd)
                        <button type="button" wire:click="openAddStock()" class="erp-stk-empty-btn">+ Add Stock</button>
                    @elseif ($statusChip !== 'all')
                        <button type="button" wire:click="setStatusChip('all')" class="erp-stk-empty-btn-secondary">Show all models</button>
                    @endif
                @endif
            </div>
        @else
            {{-- Phone & Tablet (< 1024px): Clean mobile cards --}}
            @php
                $canSeePrice = ! (auth()->user()?->isRole(\App\Enums\UserRole::FactoryManager) ?? false);
            @endphp
            <div class="erp-stk-mobile-list" role="list">
                @foreach ($stocks as $stock)
                    @php
                        $product = $stock->product;
                        $thumb = $this->thumbnailForProduct($product);
                        $avail = (int) $stock->available_qty;
                        $disp = (int) $stock->display_qty;
                        $st = $this->stockStatus($avail);

                        $displayName = trim((string) ($product?->model_name ?? '')) ?: trim((string) ($product?->model_code ?? '')) ?: 'Unknown Model';
                        $rawCode = trim((string) ($product?->model_code ?? ''));
                        $showCode = $rawCode !== '' && mb_strtolower($rawCode) !== mb_strtolower($displayName);

                        $metaBits = array_values(array_filter([
                            $showCode ? $rawCode : null,
                            filled($product?->category) ? (string) $product->category : null,
                        ]));

                        $specBits = array_values(array_filter([
                            filled($product?->default_wood_type) ? (string) $product->default_wood_type : null,
                            filled($product?->default_polish_color) ? (string) $product->default_polish_color : null,
                        ]));

                        $priceNum = ($canSeePrice && $product && (float) ($product->standard_price ?? 0) > 0)
                            ? (float) $product->standard_price
                            : null;
                    @endphp
                    <div
                        class="erp-stk-row {{ $avail <= 0 ? 'is-out' : '' }}"
                        role="listitem"
                        wire:key="stk-row-{{ $stock->id }}"
                    >
                        <button
                            type="button"
                            wire:click="openDetails({{ $stock->id }})"
                            class="erp-stk-row-main"
                        >
                            <span class="erp-stk-thumb-wrap">
                                @if ($thumb)
                                    <img src="{{ $thumb }}" alt="{{ $displayName }}" width="56" height="56" loading="lazy" class="erp-stk-thumb">
                                @else
                                    <span class="erp-stk-thumb-placeholder" aria-hidden="true">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                                        </svg>
                                    </span>
                                @endif
                            </span>

                            <span class="erp-stk-row-mid">
                                <span class="erp-stk-row-name">{{ $displayName }}</span>
                                @if (count($metaBits) > 0)
                                    <span class="erp-stk-row-sub">{{ implode(' · ', $metaBits) }}</span>
                                @endif
                                @if (count($specBits) > 0)
                                    <span class="erp-stk-row-specs">{{ implode(' · ', $specBits) }}</span>
                                @endif
                                <span class="erp-stk-row-foot">
                                    <span class="erp-stk-status-pill" data-tone="{{ $st['tone'] }}">{{ $st['label'] }}</span>
                                    @if ($priceNum !== null)
                                        <span class="erp-stk-row-price erp-money">৳ {{ number_format($priceNum, 0) }}</span>
                                    @endif
                                    @if ($disp > 0)
                                        <span class="erp-stk-row-disp">{{ $disp }} on display</span>
                                    @endif
                                </span>
                            </span>

                            <span class="erp-stk-row-qty" data-tone="{{ $st['tone'] }}">
                                @if ($avail <= 0)
                                    <span class="erp-stk-out-text">0</span>
                                    <span class="erp-stk-qty-unit">avail</span>
                                @else
                                    <span class="erp-stk-qty-num">{{ $avail }}</span>
                                    <span class="erp-stk-qty-unit">avail</span>
                                @endif
                            </span>
                        </button>

                        @if ($canAdd && $product)
                            <button
                                type="button"
                                wire:click.stop="openAddStock({{ $product->id }})"
                                class="erp-stk-plus-btn"
                                title="Add stock for {{ $product->model_name }}"
                                aria-label="Add stock for {{ $product->model_name }}"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                </svg>
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table --}}
            <div class="erp-stk-desktop-table-wrap">
                <table class="erp-stk-table">
                    <thead>
                        <tr>
                            <th class="erp-stk-th-img">Image</th>
                            <th>Model</th>
                            <th>Code</th>
                            <th>Category</th>
                            <th class="erp-stk-th-num">Available</th>
                            <th class="erp-stk-th-num">On display</th>
                            <th>Status</th>
                            <th>Last updated</th>
                            <th class="erp-stk-th-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($stocks as $stock)
                            @php
                                $product = $stock->product;
                                $thumb = $this->thumbnailForProduct($product);
                                $avail = (int) $stock->available_qty;
                                $disp = (int) $stock->display_qty;
                                $st = $this->stockStatus($avail);
                            @endphp
                            <tr
                                class="erp-stk-tr {{ $avail <= 0 ? 'is-out' : '' }}"
                                wire:key="stk-tr-{{ $stock->id }}"
                            >
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-cell-img">
                                        @if ($thumb)
                                            <img src="{{ $thumb }}" alt="{{ $product?->model_name }}" width="40" height="40" loading="lazy" class="erp-stk-table-thumb">
                                        @else
                                            <span class="erp-stk-table-thumb-placeholder" aria-hidden="true">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                                                </svg>
                                            </span>
                                        @endif
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-table-name">
                                        {{ $product?->model_name ?? 'Unknown Model' }}
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-table-code">
                                        {{ $product?->model_code }}
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn">
                                        <span class="erp-stk-cat-pill">{{ $product?->category }}</span>
                                    </button>
                                </td>
                                <td class="erp-stk-td-num">
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn is-right erp-stk-table-qty" data-tone="{{ $st['tone'] }}">
                                        {{ $avail }}
                                    </button>
                                </td>
                                <td class="erp-stk-td-num">
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn is-right erp-stk-table-muted">
                                        {{ $disp }}
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn">
                                        <span class="erp-stk-status-pill" data-tone="{{ $st['tone'] }}">{{ $st['short'] }}</span>
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-table-date">
                                        {{ $this->formatUpdated($stock) }}
                                    </button>
                                </td>
                                <td class="erp-stk-td-actions">
                                    <div class="erp-stk-desktop-actions">
                                        @if ($canAdd && $product)
                                            <button
                                                type="button"
                                                wire:click="openAddStock({{ $product->id }})"
                                                class="erp-stk-plus-btn is-sm"
                                                title="Add Stock"
                                                aria-label="Add stock for {{ $product->model_name }}"
                                            >
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                                </svg>
                                            </button>
                                        @endif

                                        <div class="erp-stk-menu-wrap" x-on:click.outside="if (openMenuId === {{ $stock->id }}) openMenuId = null">
                                            <button
                                                type="button"
                                                class="erp-stk-kebab-btn"
                                                x-on:click.stop="openMenuId = openMenuId === {{ $stock->id }} ? null : {{ $stock->id }}"
                                                aria-label="More actions"
                                            >
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                                </svg>
                                            </button>
                                            <div
                                                x-show="openMenuId === {{ $stock->id }}"
                                                x-cloak
                                                x-transition.opacity.duration.100ms
                                                class="erp-stk-dropdown erp-stk-row-dropdown"
                                                role="menu"
                                            >
                                                <button
                                                    type="button"
                                                    role="menuitem"
                                                    wire:click="openDetails({{ $stock->id }})"
                                                    x-on:click="openMenuId = null"
                                                    class="erp-stk-dropdown-item"
                                                >
                                                    Movement history
                                                </button>
                                                @if ($canAdd && $product)
                                                    <button
                                                        type="button"
                                                        role="menuitem"
                                                        wire:click="openAddStock({{ $product->id }})"
                                                        x-on:click="openMenuId = null"
                                                        class="erp-stk-dropdown-item"
                                                    >
                                                        Add stock
                                                    </button>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- 8. Compact Pagination (50 per page, hidden when <= 50) --}}
            @if ($stocks->hasPages())
                <div class="erp-stk-pagination">
                    <button type="button" wire:click="previousPage" @disabled($stocks->onFirstPage()) class="erp-stk-page-btn">Previous</button>
                    <span class="erp-stk-page-info">Page {{ $stocks->currentPage() }} of {{ $stocks->lastPage() }}</span>
                    <button type="button" wire:click="nextPage" @disabled(! $stocks->hasMorePages()) class="erp-stk-page-btn">Next</button>
                </div>
            @endif
        @endif

        {{-- 6. ADD STOCK MODAL / BOTTOM SHEET --}}
        @if ($canAdd && $addModalOpen)
            <div class="erp-stk-modal-backdrop" wire:click.self="closeAddStock">
                <div class="erp-stk-sheet" role="dialog" aria-modal="true" aria-label="Add Stock">
                    <div class="erp-stk-sheet-head">
                        <h2 class="erp-stk-sheet-title">Add Stock</h2>
                        <button type="button" wire:click="closeAddStock" class="erp-stk-sheet-close" aria-label="Close">&times;</button>
                    </div>

                    <form wire:submit.prevent="saveAddStock" class="erp-stk-sheet-body">
                        @if ($addPreview)
                            <div class="erp-stk-selected-model">
                                <div>
                                    <div class="erp-stk-selected-name">{{ $addPreview['product']->model_name }}</div>
                                    <div class="erp-stk-selected-code">{{ $addPreview['product']->model_code }} &middot; {{ $addPreview['product']->category }}</div>
                                </div>
                                <button type="button" wire:click="$set('addProductId', null)" class="erp-stk-change-btn">Change</button>
                            </div>
                        @else
                            <div class="erp-stk-field">
                                <span class="erp-stk-field-label">Select model</span>
                                <input
                                    type="search"
                                    wire:model.live.debounce.200ms="addModelSearch"
                                    placeholder="Search model name or code"
                                    class="erp-stk-input"
                                >
                                <div class="erp-stk-model-picker">
                                    @foreach ($addOptions as $opt)
                                        <button
                                            type="button"
                                            wire:click="selectAddProduct({{ $opt['id'] }})"
                                            class="erp-stk-picker-row"
                                        >
                                            @if ($opt['thumb'])
                                                <img src="{{ $opt['thumb'] }}" alt="{{ $opt['name'] }}" width="36" height="36" loading="lazy" class="erp-stk-picker-thumb">
                                            @else
                                                <span class="erp-stk-picker-thumb is-empty" aria-hidden="true"></span>
                                            @endif
                                            <span class="erp-stk-picker-info">
                                                <span class="erp-stk-picker-name">{{ $opt['name'] }}</span>
                                                <span class="erp-stk-picker-sub">{{ $opt['code'] }} &middot; Current: {{ $opt['current_qty'] }}</span>
                                            </span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Quantity with big − / + stepper buttons & numeric keypad --}}
                        <div class="erp-stk-field">
                            <span class="erp-stk-field-label">Quantity to add</span>
                            <div class="erp-stk-stepper">
                                <button type="button" wire:click="decrementAddQty" class="erp-stk-step-btn" aria-label="Decrease quantity">&minus;</button>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    inputmode="numeric"
                                    wire:model.live="addQuantity"
                                    class="erp-stk-step-input"
                                    required
                                >
                                <button type="button" wire:click="incrementAddQty" class="erp-stk-step-btn" aria-label="Increase quantity">+</button>
                            </div>
                        </div>

                        @if ($addPreview)
                            <div class="erp-stk-preview-banner">
                                Current: <strong>{{ $addPreview['current_qty'] }}</strong> &rarr; New: <strong>{{ $addPreview['new_qty'] }}</strong>
                            </div>
                        @endif

                        <label class="erp-stk-field">
                            <span class="erp-stk-field-label">On display qty (optional)</span>
                            <input
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                wire:model="addDisplayQty"
                                placeholder="Leave blank to keep current"
                                class="erp-stk-input"
                            >
                        </label>

                        <label class="erp-stk-field">
                            <span class="erp-stk-field-label">Note (optional)</span>
                            <input
                                type="text"
                                wire:model="addNotes"
                                placeholder="e.g. Received from factory batch"
                                class="erp-stk-input"
                            >
                        </label>

                        <button type="submit" wire:loading.attr="disabled" class="erp-stk-save-btn">
                            Add Stock
                        </button>
                    </form>
                </div>
            </div>
        @endif

        {{-- 5. DETAILS & MOVEMENT HISTORY SHEET --}}
        @if ($detailData)
            @php
                $dStock = $detailData['stock'];
                $dProduct = $dStock->product;
                $dMovements = $detailData['movements'];
            @endphp
            <div class="erp-stk-modal-backdrop" wire:click.self="closeDetails">
                <div class="erp-stk-sheet is-history" role="dialog" aria-modal="true" aria-label="Stock details">
                    <div class="erp-stk-sheet-head">
                        <div>
                            <h2 class="erp-stk-sheet-title">{{ $dProduct?->model_name ?? 'Showroom Stock' }}</h2>
                            <div class="erp-stk-selected-code">{{ $dProduct?->model_code }} &middot; {{ $dProduct?->category }}</div>
                        </div>
                        <button type="button" wire:click="closeDetails" class="erp-stk-sheet-close" aria-label="Close">&times;</button>
                    </div>

                    <div class="erp-stk-sheet-body">
                        <div class="erp-stk-detail-stats">
                            <div class="erp-stk-detail-box">
                                <span class="erp-stk-detail-label">Available</span>
                                <span class="erp-stk-detail-val">{{ (int) $dStock->available_qty }}</span>
                            </div>
                            <div class="erp-stk-detail-box">
                                <span class="erp-stk-detail-label">On display</span>
                                <span class="erp-stk-detail-val">{{ (int) $dStock->display_qty }}</span>
                            </div>
                        </div>

                        <div class="erp-stk-history-head">
                            <span>Recent stock movements</span>
                            @if ($canAdd && $dProduct)
                                <button
                                    type="button"
                                    wire:click="closeDetails; openAddStock({{ $dProduct->id }})"
                                    class="erp-stk-change-btn"
                                >
                                    + Add Stock
                                </button>
                            @endif
                        </div>

                        @if (count($dMovements) === 0)
                            <p class="erp-stk-history-empty">No stock movements recorded yet.</p>
                        @else
                            <div class="erp-stk-history-list">
                                @foreach ($dMovements as $mv)
                                    <div class="erp-stk-history-row">
                                        <div class="erp-stk-history-left">
                                            <div class="erp-stk-history-type">
                                                <span>{{ $mv['type_label'] }}</span>
                                                @if ($mv['order_url'] && $mv['order_invoice'])
                                                    <a href="{{ $mv['order_url'] }}" class="erp-stk-order-link">{{ $mv['order_invoice'] }}</a>
                                                @endif
                                            </div>
                                            <div class="erp-stk-history-meta">{{ $mv['date'] }} &middot; by {{ $mv['by'] }}</div>
                                            @if ($mv['notes'])
                                                <div class="erp-stk-history-note">{{ $mv['notes'] }}</div>
                                            @endif
                                        </div>
                                        <span class="erp-stk-history-qty is-{{ $mv['tone'] }}">{{ $mv['qty_text'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
