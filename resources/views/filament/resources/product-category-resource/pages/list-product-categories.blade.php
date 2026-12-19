@php
    $canCreate = $this->canCreateCategory();
    $canManage = $this->canManageRows();
    $counts = $this->getStatusCounts();
    $categories = $this->getCategories();
    $createUrl = \App\Filament\Resources\ProductCategoryResource::getUrl('create');
    $sortOptions = [
        'name_asc' => 'Name A–Z',
        'name_desc' => 'Name Z–A',
        'most_models' => 'Most models',
        'newest' => 'Newest',
    ];
@endphp

<x-filament-panels::page class="erp-categories-page">
    <div
        class="erp-cat-shell"
        x-data="{
            sortOpen: false,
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
        x-on:keydown.escape.window="sortOpen = false; openMenuId = null; closeConfirm()"
    >
        {{-- 1. Single-row Header (Title left, compact + New right) --}}
        <div class="erp-cat-header">
            <h1 class="erp-cat-title">Product Categories</h1>

            @if ($canCreate)
                <a href="{{ $createUrl }}" class="erp-cat-new-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span>New</span>
                </a>
            @endif
        </div>

        {{-- 2. Single-row Toolbar (Full-width search + small sort icon button on right) --}}
        <div class="erp-cat-toolbar">
            <div class="erp-cat-search-wrap">
                <svg class="erp-cat-search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Search categories"
                    aria-label="Search categories"
                    class="erp-cat-search-input"
                >
                @if (trim($search) !== '')
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="erp-cat-search-clear"
                        aria-label="Clear search"
                    >&times;</button>
                @endif
            </div>

            <div class="erp-cat-sort-wrap" x-on:click.outside="sortOpen = false">
                <button
                    type="button"
                    class="erp-cat-sort-btn"
                    x-on:click="sortOpen = !sortOpen"
                    :aria-expanded="sortOpen.toString()"
                    aria-label="Sort categories: {{ $this->getSortLabel() }}"
                    title="Sort: {{ $this->getSortLabel() }}"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
                    </svg>
                    <span class="erp-cat-sort-label-desktop">{{ $this->getSortLabel() }}</span>
                </button>

                <div x-show="sortOpen" x-cloak x-transition.opacity.duration.120ms class="erp-cat-dropdown erp-cat-sort-menu" role="menu">
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button
                            type="button"
                            role="menuitem"
                            wire:click="setSort('{{ $sortKey }}')"
                            x-on:click="sortOpen = false"
                            class="erp-cat-dropdown-item {{ $sort === $sortKey ? 'is-selected' : '' }}"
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

        {{-- 3. Status Tabs under Toolbar (All / Active / Archived with counts) --}}
        <div class="erp-cat-tabs" role="tablist" aria-label="Category status">
            @foreach ([
                'all' => ['label' => 'All', 'count' => $counts['all']],
                'active' => ['label' => 'Active', 'count' => $counts['active']],
                'archived' => ['label' => 'Archived', 'count' => $counts['archived']],
            ] as $tabKey => $tabMeta)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $statusTab === $tabKey ? 'true' : 'false' }}"
                    wire:click="setStatusTab('{{ $tabKey }}')"
                    class="erp-cat-tab {{ $statusTab === $tabKey ? 'is-active' : '' }}"
                >
                    <span>{{ $tabMeta['label'] }}</span>
                    <span class="erp-cat-tab-count">{{ $tabMeta['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- 4 & 5. List Container (Empty State / Mobile+Tablet Single-Line List / Desktop Table) --}}
        @if ($categories->count() === 0)
            <div class="erp-cat-empty">
                <div class="erp-cat-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.568 3H5.25A2.25 2.25 0 0 0 3 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 0 0 5.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 0 0 9.568 3Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 6h.008v.008H6V6Z" />
                    </svg>
                </div>
                <p class="erp-cat-empty-title">No categories found</p>
                @if ($canCreate)
                    <a href="{{ $createUrl }}" class="erp-cat-empty-btn">+ New Category</a>
                @endif
            </div>
        @else
            {{-- Phone & Tablet (< 1024px): Compact single-line rows (~56px), edge-to-edge on phone --}}
            <div class="erp-cat-mobile-list" role="list">
                @foreach ($categories as $category)
                    @php
                        $viewUrl = \App\Filament\Resources\ProductCategoryResource::getUrl('view', ['record' => $category]);
                        $editUrl = \App\Filament\Resources\ProductCategoryResource::getUrl('edit', ['record' => $category]);
                        $modelCount = (int) ($category->products_count ?? 0);
                        $modelLabel = $modelCount.' '.($modelCount === 1 ? 'model' : 'models');
                    @endphp
                    <div
                        class="erp-cat-row {{ ! $category->is_active ? 'is-archived' : '' }}"
                        role="listitem"
                        wire:key="cat-row-{{ $category->id }}"
                    >
                        <a href="{{ $viewUrl }}" class="erp-cat-row-link">
                            <span class="erp-cat-row-left">
                                <span class="erp-cat-row-name">{{ $category->name }}</span>
                                @if (! $category->is_active)
                                    <span class="erp-cat-archived-pill">Archived</span>
                                @endif
                            </span>
                            <span class="erp-cat-model-badge">{{ $modelLabel }}</span>
                        </a>

                        @if ($canManage)
                            <div class="erp-cat-row-menu-wrap" x-on:click.outside="if (openMenuId === {{ $category->id }}) openMenuId = null">
                                <button
                                    type="button"
                                    class="erp-cat-kebab-btn"
                                    x-on:click.stop="openMenuId = openMenuId === {{ $category->id }} ? null : {{ $category->id }}"
                                    aria-label="Actions for {{ $category->name }}"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                    </svg>
                                </button>

                                <div
                                    x-show="openMenuId === {{ $category->id }}"
                                    x-cloak
                                    x-transition.opacity.duration.100ms
                                    class="erp-cat-dropdown erp-cat-row-dropdown"
                                    role="menu"
                                >
                                    <a href="{{ $editUrl }}" class="erp-cat-dropdown-item" role="menuitem">
                                        <span>Edit</span>
                                    </a>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="erp-cat-dropdown-item {{ $category->is_active ? 'is-warning' : 'is-success' }}"
                                        x-on:click.stop="openConfirm({{ $category->id }}, @js($category->name), {{ $category->is_active ? 'true' : 'false' }})"
                                    >
                                        <span>{{ $category->is_active ? 'Archive' : 'Activate' }}</span>
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table (Name | Models | Status | Created | Actions) --}}
            <div class="erp-cat-desktop-table-wrap">
                <table class="erp-cat-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Models</th>
                            <th>Status</th>
                            <th>Created</th>
                            @if ($canManage)
                                <th class="erp-cat-th-actions">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($categories as $category)
                            @php
                                $viewUrl = \App\Filament\Resources\ProductCategoryResource::getUrl('view', ['record' => $category]);
                                $editUrl = \App\Filament\Resources\ProductCategoryResource::getUrl('edit', ['record' => $category]);
                                $modelCount = (int) ($category->products_count ?? 0);
                                $modelLabel = $modelCount.' '.($modelCount === 1 ? 'model' : 'models');
                            @endphp
                            <tr
                                class="erp-cat-tr {{ ! $category->is_active ? 'is-archived' : '' }}"
                                wire:key="cat-tr-{{ $category->id }}"
                            >
                                <td class="erp-cat-td-name">
                                    <a href="{{ $viewUrl }}" class="erp-cat-table-link">
                                        <span class="erp-cat-table-name">{{ $category->name }}</span>
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-cat-table-link">
                                        <span class="erp-cat-model-badge">{{ $modelLabel }}</span>
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ $viewUrl }}" class="erp-cat-table-link">
                                        @if ($category->is_active)
                                            <span class="erp-cat-status-active">Active</span>
                                        @else
                                            <span class="erp-cat-archived-pill">Archived</span>
                                        @endif
                                    </a>
                                </td>
                                <td class="erp-cat-td-date">
                                    <a href="{{ $viewUrl }}" class="erp-cat-table-link">
                                        {{ $this->formatCreatedDate($category) }}
                                    </a>
                                </td>
                                @if ($canManage)
                                    <td class="erp-cat-td-actions">
                                        <div class="erp-cat-desktop-actions">
                                            <a href="{{ $editUrl }}" class="erp-cat-action-link">Edit</a>
                                            <button
                                                type="button"
                                                class="erp-cat-action-link {{ $category->is_active ? 'is-warning' : 'is-success' }}"
                                                x-on:click="openConfirm({{ $category->id }}, @js($category->name), {{ $category->is_active ? 'true' : 'false' }})"
                                            >
                                                {{ $category->is_active ? 'Archive' : 'Activate' }}
                                            </button>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- 6. Compact Pagination (50 per page; Prev/Next only when > 1 page) --}}
            @if ($categories->hasPages())
                <div class="erp-cat-pagination">
                    <button
                        type="button"
                        wire:click="previousPage"
                        @disabled($categories->onFirstPage())
                        class="erp-cat-page-btn"
                    >
                        Previous
                    </button>
                    <span class="erp-cat-page-info">
                        Page {{ $categories->currentPage() }} of {{ $categories->lastPage() }}
                    </span>
                    <button
                        type="button"
                        wire:click="nextPage"
                        @disabled(! $categories->hasMorePages())
                        class="erp-cat-page-btn"
                    >
                        Next
                    </button>
                </div>
            @endif
        @endif

        {{-- Archive / Activate Confirmation Dialog --}}
        @if ($canManage)
            <div
                x-show="confirmId !== null"
                x-cloak
                x-transition.opacity.duration.150ms
                class="erp-cat-modal-backdrop"
                x-on:click.self="closeConfirm()"
            >
                <div class="erp-cat-modal" role="dialog" aria-modal="true">
                    <h2 class="erp-cat-modal-title" x-text="confirmAction + ' category?'"></h2>
                    <p class="erp-cat-modal-body">
                        Are you sure you want to <span x-text="confirmAction.toLowerCase()"></span>
                        <strong x-text="confirmName"></strong>?
                    </p>
                    <div class="erp-cat-modal-actions">
                        <button type="button" class="erp-cat-modal-cancel" x-on:click="closeConfirm()">Cancel</button>
                        <button type="button" class="erp-cat-modal-confirm" x-on:click="runConfirm()" x-text="confirmAction"></button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
