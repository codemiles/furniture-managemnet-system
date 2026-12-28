@php
    $summary = $this->getSummaryAndCounts();
    $stocks = $this->getStocks();
    $canManage = $this->canManageStock();
    $canSeePrice = ! (auth()->user()?->isRole(\App\Enums\UserRole::FactoryManager) ?? false);
    $hasSearch = $this->hasActiveSearch();
    $addOptions = $this->getAddModelOptions();
    $addPreview = $this->getSelectedAddProductPreview();
    $reducePreview = $this->getSelectedReduceProductPreview();
    $detailData = $this->getDetailSheetData();
@endphp

<x-filament-panels::page class="erp-stock-page erp-showroom-stock-page erp-factory-ready-stock-page">
    <div
        class="erp-stk-shell"
        x-data="{ sortOpen: false }"
        x-on:keydown.escape.window="sortOpen = false"
    >
        {{-- 1. Header --}}
        <div class="erp-stk-header">
            <h1 class="erp-stk-title">Factory Ready Stock</h1>

            @if ($canManage)
                <button
                    type="button"
                    wire:click="openAddStock()"
                    class="erp-stk-add-btn"
                >
                    <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span>Add Ready Stock</span>
                </button>
            @endif
        </div>

        {{-- 2. Summary strip --}}
        <div class="erp-stk-summary" aria-label="Factory ready stock summary">
            <span class="erp-stk-summary-pill">
                <strong>{{ $summary['models'] }}</strong> {{ \Illuminate\Support\Str::plural('model', $summary['models']) }}
            </span>
            <span class="erp-stk-summary-dot" aria-hidden="true">·</span>
            <span class="erp-stk-summary-pill">
                <strong>{{ $summary['total_ready'] }}</strong> {{ \Illuminate\Support\Str::plural('unit', $summary['total_ready']) }} ready at factory
            </span>
        </div>

        {{-- 3. Search + Sort --}}
        <div class="erp-stk-toolbar">
            <div class="erp-stk-search-wrap">
                <svg width="18" height="18" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="erp-stk-search-icon" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Search model, wood, polish, or note..."
                    aria-label="Search factory ready stock"
                    class="erp-stk-search-input"
                />
                @if ($hasSearch)
                    <button type="button" wire:click="$set('search', '')" class="erp-stk-search-clear" aria-label="Clear search">
                        <svg width="14" height="14" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                @endif
            </div>

            <div class="erp-stk-sort-wrap" x-on:click.outside="sortOpen = false">
                <button type="button" class="erp-stk-sort-btn" x-on:click="sortOpen = !sortOpen" aria-haspopup="menu">
                    <span>{{ $this->getSortLabel() }}</span>
                    <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                </button>
                <div x-show="sortOpen" x-cloak class="erp-stk-dropdown" role="menu">
                    @foreach ([
                        'recently_updated' => 'Recently updated',
                        'name_asc' => 'Name A–Z',
                        'highest_stock' => 'Most ready first',
                        'lowest_stock' => 'Lowest ready first',
                    ] as $sortKey => $sortText)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-stk-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
                        >
                            {{ $sortText }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- 4. Filter chips --}}
        <div class="erp-stk-chips" role="tablist" aria-label="Filter factory ready stock">
            @foreach ([
                'all' => ['label' => 'All', 'count' => $summary['models']],
                'in_stock' => ['label' => 'Ready', 'count' => $summary['in_stock']],
                'low_stock' => ['label' => 'Low', 'count' => $summary['low_stock']],
                'out_of_stock' => ['label' => 'Out', 'count' => $summary['out_of_stock']],
            ] as $chipKey => $chipData)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $statusChip === $chipKey ? 'true' : 'false' }}"
                    wire:click="setStatusChip('{{ $chipKey }}')"
                    class="erp-stk-chip {{ $statusChip === $chipKey ? 'is-active' : '' }}"
                >
                    <span>{{ $chipData['label'] }}</span>
                    <span class="erp-stk-chip-count">{{ $chipData['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 5. Empty State / Mobile Cards / Desktop Table --}}
        @if ($stocks->count() === 0)
            <div class="erp-stk-empty">
                <div class="erp-stk-empty-icon" aria-hidden="true">
                    <svg width="28" height="28" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z" />
                    </svg>
                </div>
                @if ($hasSearch)
                    <p class="erp-stk-empty-title">No factory ready models match your search</p>
                    <button type="button" wire:click="clearFilters" class="erp-stk-empty-btn-secondary">Clear</button>
                @else
                    <p class="erp-stk-empty-title">{{ $this->getEmptyChipMessage() }}</p>
                    @if ($statusChip === 'all' && $canManage)
                        <button type="button" wire:click="openAddStock()" class="erp-stk-empty-btn">+ Add Ready Stock</button>
                    @elseif ($statusChip !== 'all')
                        <button type="button" wire:click="setStatusChip('all')" class="erp-stk-empty-btn-secondary">Show all models</button>
                    @endif
                @endif
            </div>
        @else
            {{-- Mobile & Tablet (< 1024px) --}}
            <div class="erp-stk-mobile-list" role="list">
                @foreach ($stocks as $stock)
                    @php
                        $product = $stock->product;
                        $thumb = $this->thumbnailForProduct($product);
                        $ready = (int) $stock->ready_qty;
                        $st = $this->stockStatus($ready);

                        $displayName = trim((string) ($product?->model_name ?? '')) ?: trim((string) ($product?->model_code ?? '')) ?: 'Unknown Model';
                        $rawCode = trim((string) ($product?->model_code ?? ''));
                        $showCode = $rawCode !== '' && mb_strtolower($rawCode) !== mb_strtolower($displayName);

                        $metaBits = array_values(array_filter([
                            $showCode ? $rawCode : null,
                            filled($product?->category) ? (string) $product->category : null,
                        ]));

                        $specBits = array_values(array_filter([
                            filled($stock->wood_type) ? (string) $stock->wood_type : null,
                            filled($stock->polish_color) ? (string) $stock->polish_color : null,
                        ]));

                        $priceNum = ($canSeePrice && $product && (float) ($product->standard_price ?? 0) > 0)
                            ? (float) $product->standard_price
                            : null;
                    @endphp
                    <div class="erp-stk-row {{ $ready <= 0 ? 'is-out' : '' }}" role="listitem" wire:key="fstk-row-{{ $stock->id }}">
                        <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-row-main">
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
                                @if (filled($stock->notes))
                                    <span class="erp-stk-row-disp">{{ \Illuminate\Support\Str::limit($stock->notes, 60) }}</span>
                                @endif
                                <span class="erp-stk-row-foot">
                                    <span class="erp-stk-status-pill" data-tone="{{ $st['tone'] }}">{{ $st['label'] }}</span>
                                    @if ($priceNum !== null)
                                        <span class="erp-stk-row-price erp-money">৳ {{ number_format($priceNum, 0) }}</span>
                                    @endif
                                </span>
                            </span>

                            <span class="erp-stk-row-qty" data-tone="{{ $st['tone'] }}">
                                <span class="{{ $ready <= 0 ? 'erp-stk-out-text' : 'erp-stk-qty-num' }}">{{ $ready }}</span>
                                <span class="erp-stk-qty-unit">ready</span>
                            </span>
                        </button>

                        @if ($canManage && $product)
                            <div style="display:flex;flex-direction:column;gap:4px;padding-right:8px;">
                                <button
                                    type="button"
                                    wire:click.stop="openAddStock({{ $product->id }})"
                                    class="erp-stk-plus-btn is-sm"
                                    title="Add ready stock for {{ $displayName }}"
                                    aria-label="Add ready stock for {{ $displayName }}"
                                >
                                    <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                </button>
                                @if ($ready > 0)
                                    <button
                                        type="button"
                                        wire:click.stop="openReduceStock({{ $product->id }})"
                                        class="erp-stk-plus-btn is-sm"
                                        style="background:#fef2f2;color:#b91c1c;border-color:#fecaca;"
                                        title="Dispatch / reduce ready stock for {{ $displayName }}"
                                        aria-label="Reduce ready stock for {{ $displayName }}"
                                    >
                                        <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14" />
                                        </svg>
                                    </button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px) --}}
            <div class="erp-stk-desktop-table-wrap">
                <table class="erp-stk-table">
                    <thead>
                        <tr>
                            <th class="erp-stk-th-img">Image</th>
                            <th>Model</th>
                            <th>Category</th>
                            <th>Wood / Finish</th>
                            <th>Note</th>
                            <th class="erp-stk-th-num">Ready Qty</th>
                            <th>Status</th>
                            <th>Updated</th>
                            <th class="erp-stk-th-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($stocks as $stock)
                            @php
                                $product = $stock->product;
                                $thumb = $this->thumbnailForProduct($product);
                                $ready = (int) $stock->ready_qty;
                                $st = $this->stockStatus($ready);
                                $displayName = trim((string) ($product?->model_name ?? '')) ?: trim((string) ($product?->model_code ?? '')) ?: 'Unknown Model';
                                $specLine = implode(' · ', array_filter([$stock->wood_type, $stock->polish_color]));
                            @endphp
                            <tr class="erp-stk-tr {{ $ready <= 0 ? 'is-out' : '' }}" wire:key="fstk-tr-{{ $stock->id }}">
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-cell-img">
                                        @if ($thumb)
                                            <img src="{{ $thumb }}" alt="{{ $displayName }}" width="40" height="40" loading="lazy" class="erp-stk-table-thumb">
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
                                        {{ $displayName }}
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn">
                                        <span class="erp-stk-cat-pill">{{ $product?->category ?? '—' }}</span>
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-table-muted">
                                        {{ $specLine !== '' ? $specLine : '—' }}
                                    </button>
                                </td>
                                <td>
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn erp-stk-table-muted">
                                        {{ filled($stock->notes) ? \Illuminate\Support\Str::limit($stock->notes, 40) : '—' }}
                                    </button>
                                </td>
                                <td class="erp-stk-td-num">
                                    <button type="button" wire:click="openDetails({{ $stock->id }})" class="erp-stk-cell-btn is-right erp-stk-table-qty" data-tone="{{ $st['tone'] }}">
                                        {{ $ready }}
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
                                        @if ($canManage && $product)
                                            <button type="button" wire:click="openAddStock({{ $product->id }})" class="erp-stk-plus-btn is-sm" title="Add ready stock">+</button>
                                            @if ($ready > 0)
                                                <button type="button" wire:click="openReduceStock({{ $product->id }})" class="erp-stk-plus-btn is-sm" style="background:#fef2f2;color:#b91c1c;border-color:#fecaca;" title="Dispatch / reduce">−</button>
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($stocks->hasPages())
                <div class="erp-stk-pagination">
                    {{ $stocks->links() }}
                </div>
            @endif
        @endif

        {{-- ADD READY STOCK MODAL (Factory Manager only) --}}
        @if ($addModalOpen && $canManage)
            <div class="erp-stk-modal-backdrop" wire:click.self="closeAddStock" role="dialog" aria-modal="true" aria-label="Add Factory Ready Stock">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">Add Factory Ready Stock</h2>
                        <button type="button" wire:click="closeAddStock" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>

                    <div class="erp-stk-modal-body">
                        @if ($addPreview)
                            <div class="erp-stk-selected-card">
                                <div>
                                    <div class="erp-stk-selected-name">{{ $addPreview['product']->model_name }}</div>
                                    <div class="erp-stk-selected-sub">
                                        Current ready: <strong>{{ $addPreview['current_qty'] }}</strong> → New ready: <strong>{{ $addPreview['new_qty'] }}</strong>
                                    </div>
                                </div>
                                <button type="button" wire:click="$set('addProductId', null)" class="erp-stk-change-link">Change</button>
                            </div>
                        @else
                            <div class="erp-stk-field">
                                <label class="erp-stk-label">Select Model</label>
                                <input
                                    type="search"
                                    wire:model.live.debounce.250ms="addModelSearch"
                                    placeholder="Search model code or name..."
                                    class="erp-stk-input"
                                />
                                <div class="erp-stk-model-list">
                                    @forelse ($addOptions as $opt)
                                        <button
                                            type="button"
                                            wire:click="selectAddProduct({{ $opt['id'] }})"
                                            class="erp-stk-model-opt"
                                        >
                                            <span>{{ $opt['name'] }}@if ($opt['category']) · {{ $opt['category'] }}@endif</span>
                                            <span class="erp-stk-model-opt-qty">{{ $opt['current_qty'] }} ready</span>
                                        </button>
                                    @empty
                                        <p class="erp-stk-empty-sub">No active models found.</p>
                                    @endforelse
                                </div>
                            </div>
                        @endif

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Quantity Ready to Add</label>
                            <div class="erp-stk-stepper">
                                <button type="button" wire:click="decrementAddQty" class="erp-stk-step-btn">−</button>
                                <input type="number" min="1" wire:model.live="addQuantity" class="erp-stk-step-input" />
                                <button type="button" wire:click="incrementAddQty" class="erp-stk-step-btn">+</button>
                            </div>
                        </div>

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Wood Type (Optional)</label>
                            <input type="text" wire:model="addWoodType" placeholder="e.g. Meheguni, Shegun" class="erp-stk-input" />
                        </div>

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Polish / Finish Status (Optional)</label>
                            <input type="text" wire:model="addPolishColor" placeholder="e.g. Raw / Unpolished, Hand Polish, Natural" class="erp-stk-input" />
                        </div>

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Note (Optional)</label>
                            <textarea rows="2" wire:model="addNotes" placeholder="e.g. Ready at factory bay 2" class="erp-stk-input"></textarea>
                        </div>
                    </div>

                    <div class="erp-stk-modal-foot">
                        <button type="button" wire:click="closeAddStock" class="erp-stk-btn-secondary">Cancel</button>
                        <button type="button" wire:click="saveAddStock" wire:loading.attr="disabled" class="erp-stk-btn-primary">
                            Save Ready Stock
                        </button>
                    </div>
                </div>
            </div>
        @endif

        {{-- REDUCE / DISPATCH STOCK MODAL (Factory Manager only) --}}
        @if ($reduceModalOpen && $canManage && $reducePreview)
            <div class="erp-stk-modal-backdrop" wire:click.self="closeReduceStock" role="dialog" aria-modal="true" aria-label="Dispatch or Reduce Factory Ready Stock">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">Dispatch / Reduce Ready Stock</h2>
                        <button type="button" wire:click="closeReduceStock" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>

                    <div class="erp-stk-modal-body">
                        <div class="erp-stk-selected-card">
                            <div>
                                <div class="erp-stk-selected-name">{{ $reducePreview['product']->model_name }}</div>
                                <div class="erp-stk-selected-sub">
                                    Current ready: <strong>{{ $reducePreview['current_qty'] }}</strong> → Remaining: <strong>{{ $reducePreview['new_qty'] }}</strong>
                                </div>
                            </div>
                        </div>

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Quantity to Remove / Send</label>
                            <div class="erp-stk-stepper">
                                <button type="button" wire:click="decrementReduceQty" class="erp-stk-step-btn">−</button>
                                <input type="number" min="1" max="{{ $reducePreview['current_qty'] }}" wire:model.live="reduceQuantity" class="erp-stk-step-input" />
                                <button type="button" wire:click="incrementReduceQty" class="erp-stk-step-btn">+</button>
                            </div>
                        </div>

                        <div class="erp-stk-field">
                            <label class="erp-stk-label">Reason / Note (Optional)</label>
                            <textarea rows="2" wire:model="reduceNotes" placeholder="e.g. Sent to showroom, used for INV-0012" class="erp-stk-input"></textarea>
                        </div>
                    </div>

                    <div class="erp-stk-modal-foot">
                        <button type="button" wire:click="closeReduceStock" class="erp-stk-btn-secondary">Cancel</button>
                        <button type="button" wire:click="saveReduceStock" wire:loading.attr="disabled" class="erp-stk-btn-primary">
                            Confirm Reduce
                        </button>
                    </div>
                </div>
            </div>
        @endif

        {{-- DETAILS & MOVEMENT HISTORY SHEET (All staff roles) --}}
        @if ($detailData)
            @php
                $dStock = $detailData['stock'];
                $dProduct = $dStock->product;
                $dMoves = $detailData['movements'];
            @endphp
            <div class="erp-stk-modal-backdrop" wire:click.self="closeDetails" role="dialog" aria-modal="true" aria-label="Factory Ready Stock Details">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">{{ $dProduct?->model_name ?? 'Factory Ready Stock' }}</h2>
                        <button type="button" wire:click="closeDetails" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>

                    <div class="erp-stk-modal-body">
                        <div class="erp-stk-selected-card">
                            <div>
                                <div class="erp-stk-selected-name">{{ (int) $dStock->ready_qty }} ready at factory</div>
                                <div class="erp-stk-selected-sub">
                                    @if (filled($dStock->wood_type) || filled($dStock->polish_color))
                                        {{ implode(' · ', array_filter([$dStock->wood_type, $dStock->polish_color])) }}
                                    @endif
                                    @if ($dStock->updatedBy?->name)
                                        · Updated by {{ $dStock->updatedBy->name }}
                                    @endif
                                </div>
                                @if (filled($dStock->notes))
                                    <div class="erp-stk-selected-sub" style="margin-top:4px;">{{ $dStock->notes }}</div>
                                @endif
                            </div>
                        </div>

                        <h3 class="erp-stk-history-title" style="margin:12px 0 8px;font-size:0.85rem;font-weight:700;color:#44403c;">Recent factory stock movements</h3>

                        @forelse ($dMoves as $m)
                            <div class="erp-stk-move-row">
                                <div>
                                    <div class="erp-stk-move-label">{{ $m['type_label'] }}</div>
                                    <div class="erp-stk-move-meta">{{ $m['date'] }} · {{ $m['by'] }}</div>
                                    @if ($m['notes'])
                                        <div class="erp-stk-move-note">{{ $m['notes'] }}</div>
                                    @endif
                                </div>
                                <span class="erp-stk-move-qty" data-tone="{{ $m['tone'] }}">{{ $m['qty_text'] }}</span>
                            </div>
                        @empty
                            <p class="erp-stk-empty-sub">No stock movements recorded yet.</p>
                        @endforelse
                    </div>

                    <div class="erp-stk-modal-foot">
                        <button type="button" wire:click="closeDetails" class="erp-stk-btn-secondary">Close</button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
