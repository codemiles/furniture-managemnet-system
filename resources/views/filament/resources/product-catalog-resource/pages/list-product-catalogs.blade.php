@php
    $canCreate = $this->canCreateModel();
    $canManage = $this->canManageRows();
    $canSeePrice = $this->canSeePrice();
    $chips = $this->getCategoryChips();
    $models = $this->getModels();
    $activeFilterCount = $this->getActiveFilterCount();
    $hasSearchOrFilter = $this->hasActiveSearchOrFilter();
    $createUrl = \App\Filament\Resources\ProductCatalogResource::getUrl('create');

    $sortOptions = [
        'name_asc' => 'Name A–Z',
    ];
    if ($canSeePrice) {
        $sortOptions['price_asc'] = 'Price low–high';
        $sortOptions['price_desc'] = 'Price high–low';
    }
    $sortOptions['newest'] = 'Newest';
@endphp

<x-filament-panels::page class="erp-models-page">
    <div
        class="erp-mod-shell"
        x-data="{
            sortOpen: false,
            filterOpen: false,
            openMenuId: null,
            confirmId: null,
            confirmName: '',
            confirmAction: '',
            openConfirm(id, name, isActive) {
                this.openMenuId = null;
                this.confirmId = id;
                this.confirmName = name;
                this.confirmAction = isActive ? 'Archive' : 'Activate';
            },
            closeConfirm() {
                this.confirmId = null;
                this.confirmName = '';
                this.confirmAction = '';
            },
            runConfirm() {
                if (this.confirmId !== null) {
                    const id = this.confirmId;
                    this.closeConfirm();
                    $wire.toggleActive(id);
                }
            }
        }"
        x-on:keydown.escape.window="sortOpen = false; filterOpen = false; openMenuId = null; closeConfirm()"
    >
        {{-- 1. Single-row Header ("Product Models" left, "+ New" phone / "+ New Model" tablet+desktop right) --}}
        <div class="erp-mod-header">
            <h1 class="erp-mod-title">Product Models</h1>

            @if ($canCreate)
                <a href="{{ $createUrl }}" class="erp-mod-new-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span class="erp-mod-new-label-phone">New</span>
                    <span class="erp-mod-new-label-wide">New Model</span>
                </a>
            @endif
        </div>

        {{-- 2. Single-row Toolbar (Full-width search + sort button + filter button with corner badge) --}}
        <div class="erp-mod-toolbar">
            <div class="erp-mod-search-wrap">
                <svg class="erp-mod-search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Search name or code"
                    aria-label="Search name or code"
                    class="erp-mod-search-input"
                >
                @if (trim($search) !== '')
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="erp-mod-search-clear"
                        aria-label="Clear search"
                    >&times;</button>
                @endif
            </div>

            {{-- Sort Dropdown --}}
            <div class="erp-mod-tool-wrap" x-on:click.outside="sortOpen = false">
                <button
                    type="button"
                    class="erp-mod-tool-btn"
                    x-on:click="filterOpen = false; sortOpen = !sortOpen"
                    :aria-expanded="sortOpen.toString()"
                    aria-label="Sort models: {{ $this->getSortLabel() }}"
                    title="Sort: {{ $this->getSortLabel() }}"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
                    </svg>
                    <span class="erp-mod-tool-label-desktop">{{ $this->getSortLabel() }}</span>
                </button>

                <div x-show="sortOpen" x-cloak x-transition.opacity.duration.120ms class="erp-mod-dropdown" role="menu">
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-mod-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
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

            {{-- Filter Sheet Trigger --}}
            <div class="erp-mod-tool-wrap">
                <button
                    type="button"
                    class="erp-mod-tool-btn erp-mod-filter-btn {{ $activeFilterCount > 0 ? 'has-filter' : '' }}"
                    x-on:click="sortOpen = false; filterOpen = true"
                    aria-label="Filter models"
                    title="Filter models"
                >
                    <span class="erp-mod-icon-badge-wrap">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 0 1-.659 1.591l-5.432 5.432a2.25 2.25 0 0 0-.659 1.591v2.927a2.25 2.25 0 0 1-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 0 0-.659-1.591L3.659 7.409A2.25 2.25 0 0 1 3 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0 1 12 3Z" />
                        </svg>
                        @if ($activeFilterCount > 0)
                            <span class="erp-mod-filter-badge">{{ $activeFilterCount }}</span>
                        @endif
                    </span>
                    <span class="erp-mod-tool-label-desktop">Filter</span>
                </button>
            </div>
        </div>

        {{-- 3. Horizontally Scrollable Category Chips (All + Active Categories with counts) --}}
        <div class="erp-mod-chips" role="tablist" aria-label="Filter by category">
            @foreach ($chips as $chip)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $category === $chip['name'] ? 'true' : 'false' }}"
                    wire:click="setCategory(@js($chip['name']))"
                    class="erp-mod-chip {{ $category === $chip['name'] ? 'is-active' : '' }}"
                >
                    <span>{{ $chip['label'] }}</span>
                    <span class="erp-mod-chip-count">{{ $chip['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 4 & 5. Empty State / Mobile+Tablet List / Desktop Table --}}
        @if ($models->count() === 0)
            <div class="erp-mod-empty">
                <div class="erp-mod-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z" />
                    </svg>
                </div>
                @if ($hasSearchOrFilter)
                    <p class="erp-mod-empty-title">No models match your search</p>
                    <button type="button" wire:click="clearFilters" class="erp-mod-empty-btn-secondary">
                        Clear filters
                    </button>
                @else
                    <p class="erp-mod-empty-title">No models found</p>
                    @if ($canCreate)
                        <a href="{{ $createUrl }}" class="erp-mod-empty-btn">+ New Model</a>
                    @endif
                @endif
            </div>
        @else
            {{-- Phone & Tablet (< 1024px): ~72px rows, 56x56 thumb, edge-to-edge on phone --}}
            <div class="erp-mod-mobile-list" role="list">
                @foreach ($models as $model)
                    @php
                        $viewUrl = \App\Filament\Resources\ProductCatalogResource::getUrl('view', ['record' => $model]);
                        $editUrl = \App\Filament\Resources\ProductCatalogResource::getUrl('edit', ['record' => $model]);
                        $thumbSrc = $this->thumbnailSrc($model);
                    @endphp
                    <div
                        class="erp-mod-row {{ ! $model->is_active ? 'is-archived' : '' }}"
                        role="listitem"
                        wire:key="mod-row-{{ $model->id }}"
                    >
                        <a href="{{ $viewUrl }}" class="erp-mod-row-link">
                            <span class="erp-mod-thumb-wrap">
                                @if ($thumbSrc)
                                    <img
                                        src="{{ $thumbSrc }}"
                                        alt="{{ $model->model_name }}"
                                        width="56"
                                        height="56"
                                        loading="lazy"
                                        class="erp-mod-thumb"
                                    >
                                @else
                                    <span class="erp-mod-thumb-placeholder" aria-hidden="true">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                                        </svg>
                                    </span>
                                @endif
                            </span>

                            <span class="erp-mod-row-mid">
                                <span class="erp-mod-row-line1">
                                    <span class="erp-mod-row-name">{{ $model->model_name }}</span>
                                    @if (! $model->is_active)
                                        <span class="erp-mod-archived-pill">Archived</span>
                                    @endif
                                </span>
                                @php
                                    $sameCodeName = strcasecmp(trim((string) $model->model_code), trim((string) $model->model_name)) === 0;
                                    $metaLine = $sameCodeName
                                        ? (string) $model->category
                                        : collect([$model->model_code, $model->category])->filter()->implode(' · ');
                                @endphp
                                <span class="erp-mod-row-meta">{{ $metaLine }}</span>
                            </span>

                            @if ($canSeePrice)
                                <span class="erp-mod-row-price">{{ $this->formatPrice($model) }}</span>
                            @endif
                        </a>

                        @if ($canManage)
                            <div class="erp-mod-row-menu-wrap" x-on:click.outside="if (openMenuId === {{ $model->id }}) openMenuId = null">
                                <button
                                    type="button"
                                    class="erp-mod-kebab-btn"
                                    x-on:click.stop="openMenuId = openMenuId === {{ $model->id }} ? null : {{ $model->id }}"
                                    aria-label="Actions for {{ $model->model_name }}"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                    </svg>
                                </button>

                                <div
                                    x-show="openMenuId === {{ $model->id }}"
                                    x-cloak
                                    x-transition.opacity.duration.100ms
                                    class="erp-mod-dropdown erp-mod-row-dropdown"
                                    role="menu"
                                >
                                    <a href="{{ $editUrl }}" class="erp-mod-dropdown-item" role="menuitem">
                                        <span>Edit</span>
                                    </a>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="erp-mod-dropdown-item {{ $model->is_active ? 'is-warning' : 'is-success' }}"
                                        x-on:click.stop="openConfirm({{ $model->id }}, @js($model->model_name), {{ $model->is_active ? 'true' : 'false' }})"
                                    >
                                        <span>{{ $model->is_active ? 'Archive' : 'Activate' }}</span>
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table (Image | Model name | Code | Category | Price | Status | Actions) --}}
            <div class="erp-mod-desktop-table-wrap">
                <table class="erp-mod-table">
                    <thead>
                        <tr>
                            <th class="erp-mod-th-img">Image</th>
                            <th>Model name</th>
                            <th>Code</th>
                            <th>Category</th>
                            @if ($canSeePrice)
                                <th class="erp-mod-th-price">Price</th>
                            @endif
                            <th>Status</th>
                            @if ($canManage)
                                <th class="erp-mod-th-actions">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($models as $model)
                            @php
                                $viewUrl = \App\Filament\Resources\ProductCatalogResource::getUrl('view', ['record' => $model]);
                                $editUrl = \App\Filament\Resources\ProductCatalogResource::getUrl('edit', ['record' => $model]);
                                $thumbSrc = $this->thumbnailSrc($model);
                            @endphp
                            <tr
                                class="erp-mod-tr {{ ! $model->is_active ? 'is-archived' : '' }}"
                                wire:key="mod-tr-{{ $model->id }}"
                            >
                                <td class="erp-mod-td-img">
                                    <a href="{{ $viewUrl }}" class="erp-mod-table-link erp-mod-table-img-link">
                                        @if ($thumbSrc)
                                            <img
                                                src="{{ $thumbSrc }}"
                                                alt="{{ $model->model_name }}"
                                                width="40"
                                                height="40"
                                                loading="lazy"
                                                class="erp-mod-table-thumb"
                                            >
                                        @else
                                            <span class="erp-mod-table-thumb-placeholder" aria-hidden="true">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                                                </svg>
                                            </span>
                                        @endif
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-mod-table-link">
                                        <span class="erp-mod-table-name">{{ $model->model_name }}</span>
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-mod-table-link erp-mod-table-code">
                                        {{ $model->model_code }}
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-mod-table-link">
                                        <span class="erp-mod-cat-pill">{{ $model->category }}</span>
                                    </a>
                                </td>
                                @if ($canSeePrice)
                                    <td class="erp-mod-td-price">
                                        <a href="{{ $viewUrl }}" class="erp-mod-table-link erp-mod-table-price">
                                            {{ $this->formatPrice($model) }}
                                        </a>
                                    </td>
                                @endif
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-mod-table-link">
                                        @if ($model->is_active)
                                            <span class="erp-mod-status-active">Active</span>
                                        @else
                                            <span class="erp-mod-archived-pill">Archived</span>
                                        @endif
                                    </a>
                                </td>
                                @if ($canManage)
                                    <td class="erp-mod-td-actions">
                                        <div class="erp-mod-desktop-actions">
                                            <a href="{{ $editUrl }}" class="erp-mod-action-link">Edit</a>
                                            <button
                                                type="button"
                                                class="erp-mod-action-link {{ $model->is_active ? 'is-warning' : 'is-success' }}"
                                                x-on:click="openConfirm({{ $model->id }}, @js($model->model_name), {{ $model->is_active ? 'true' : 'false' }})"
                                            >
                                                {{ $model->is_active ? 'Archive' : 'Activate' }}
                                            </button>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- 7. Compact Pagination (50 per page, hidden when <= 50 items) --}}
            @if ($models->hasPages())
                <div class="erp-mod-pagination">
                    <button
                        type="button"
                        wire:click="previousPage"
                        @disabled($models->onFirstPage())
                        class="erp-mod-page-btn"
                    >
                        Previous
                    </button>
                    <span class="erp-mod-page-info">
                        Page {{ $models->currentPage() }} of {{ $models->lastPage() }}
                    </span>
                    <button
                        type="button"
                        wire:click="nextPage"
                        @disabled(! $models->hasMorePages())
                        class="erp-mod-page-btn"
                    >
                        Next
                    </button>
                </div>
            @endif
        @endif

        {{-- Filter Sheet (Status: Active / Archived / All) --}}
        <div
            x-show="filterOpen"
            x-cloak
            x-transition.opacity.duration.150ms
            class="erp-mod-modal-backdrop"
            x-on:click.self="filterOpen = false"
        >
            <div class="erp-mod-sheet" role="dialog" aria-modal="true" aria-label="Filter models">
                <div class="erp-mod-sheet-header">
                    <h2 class="erp-mod-sheet-title">Filter Models</h2>
                    <button type="button" class="erp-mod-sheet-close" x-on:click="filterOpen = false" aria-label="Close">&times;</button>
                </div>

                <div class="erp-mod-sheet-body">
                    <div class="erp-mod-sheet-group">
                        <span class="erp-mod-sheet-label">Status</span>
                        @if ($canManage)
                            <div class="erp-mod-status-options">
                                @foreach ([
                                    'active' => 'Active',
                                    'archived' => 'Archived',
                                    'all' => 'All',
                                ] as $stKey => $stLabel)
                                    <button
                                        type="button"
                                        wire:click="setStatusFilter('{{ $stKey }}')"
                                        x-on:click="filterOpen = false"
                                        class="erp-mod-status-opt {{ $statusFilter === $stKey ? 'is-selected' : '' }}"
                                    >
                                        {{ $stLabel }}
                                    </button>
                                @endforeach
                            </div>
                        @else
                            <p class="erp-mod-sheet-hint">Showing active models only.</p>
                        @endif
                    </div>
                </div>

                <div class="erp-mod-sheet-footer">
                    <button
                        type="button"
                        wire:click="clearFilters"
                        x-on:click="filterOpen = false"
                        class="erp-mod-modal-cancel"
                    >
                        Reset
                    </button>
                    <button
                        type="button"
                        x-on:click="filterOpen = false"
                        class="erp-mod-modal-confirm"
                    >
                        Done
                    </button>
                </div>
            </div>
        </div>

        {{-- Archive / Activate Confirmation Dialog --}}
        @if ($canManage)
            <div
                x-show="confirmId !== null"
                x-cloak
                x-transition.opacity.duration.150ms
                class="erp-mod-modal-backdrop"
                x-on:click.self="closeConfirm()"
            >
                <div class="erp-mod-modal" role="dialog" aria-modal="true">
                    <h2 class="erp-mod-modal-title" x-text="confirmAction + ' model?'"></h2>
                    <p class="erp-mod-modal-body">
                        Are you sure you want to <span x-text="confirmAction.toLowerCase()"></span>
                        <strong x-text="confirmName"></strong>?
                    </p>
                    <div class="erp-mod-modal-actions">
                        <button type="button" class="erp-mod-modal-cancel" x-on:click="closeConfirm()">Cancel</button>
                        <button type="button" class="erp-mod-modal-confirm" x-on:click="runConfirm()" x-text="confirmAction"></button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
