@php
    $users = $this->getUsers();
    $roles = \App\Enums\UserRole::cases();
    $hasFilters = trim($search) !== '' || $roleFilter !== '' || $statusFilter !== '';
    $currentUserId = auth()->id();
@endphp

<x-filament-panels::page class="erp-users-page">
    <div class="erp-usr-shell">
        {{-- Header --}}
        <div class="erp-usr-header">
            <h1 class="erp-usr-title">Users</h1>
            <a href="{{ $this->getCreateUrl() }}" class="erp-exp-add-btn">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                </svg>
                <span>Add user</span>
            </a>
        </div>

        {{-- Search --}}
        <div class="erp-exp-search-wrap">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="erp-exp-search-icon" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Search name, phone, or email..."
                aria-label="Search users"
                class="erp-exp-search-input"
            />
            @if (trim($search) !== '')
                <button type="button" wire:click="$set('search', '')" class="erp-exp-search-clear" aria-label="Clear search">✕</button>
            @endif
        </div>

        {{-- Filters: Role + Status --}}
        <div class="erp-usr-filters">
            <select wire:model.live="roleFilter" aria-label="Filter by role" class="erp-usr-select">
                <option value="">All roles</option>
                @foreach ($roles as $r)
                    <option value="{{ $r->value }}">{{ $r->label() }}</option>
                @endforeach
            </select>

            <select wire:model.live="statusFilter" aria-label="Filter by status" class="erp-usr-select">
                <option value="">All statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
            </select>

            @if ($hasFilters)
                <button type="button" wire:click="clearFilters" class="erp-usr-clear-btn">Reset</button>
            @endif
        </div>

        {{-- Cards List --}}
        @if ($users->count() === 0)
            <div class="erp-exp-empty">
                <p class="erp-exp-empty-title">No users match your filter</p>
                @if ($hasFilters)
                    <button type="button" wire:click="clearFilters" class="erp-exp-empty-btn-secondary">Clear filters</button>
                @endif
            </div>
        @else
            <div class="erp-usr-grid" role="list">
                @foreach ($users as $u)
                    @php
                        $isSelf = $u->id === $currentUserId;
                        $isActive = $u->isActive();
                        $isLastSuper = $isActive && $this->isLastActiveSuperAdmin($u);
                        $avatar = $u->getFilamentAvatarUrl();
                    @endphp
                    <article class="erp-usr-card {{ $isActive ? '' : 'is-inactive' }}" role="listitem" wire:key="usr-card-{{ $u->id }}">
                        <div class="erp-usr-card-top">
                            <div class="erp-usr-avatar">
                                @if ($avatar)
                                    <img src="{{ $avatar }}" alt="{{ $u->name }}" width="44" height="44" loading="lazy">
                                @else
                                    <span>{{ $this->initialsFor($u) }}</span>
                                @endif
                            </div>

                            <div class="erp-usr-identity">
                                <div class="erp-usr-name-row">
                                    <span class="erp-usr-name">{{ $u->name }}</span>
                                    @if ($isSelf)
                                        <span class="erp-usr-you-pill">You</span>
                                    @endif
                                </div>
                                <div class="erp-usr-chips">
                                    <span class="erp-usr-role-chip">{{ $u->role->label() }}</span>
                                    <span class="erp-usr-status-chip {{ $isActive ? 'is-active' : 'is-inactive' }}">
                                        {{ $isActive ? 'Active' : 'Inactive' }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="erp-usr-contact">
                            @if (filled($u->phone))
                                <span>{{ $u->phone }}</span>
                            @endif
                            @if (filled($u->phone) && filled($u->email))
                                <span aria-hidden="true">·</span>
                            @endif
                            @if (filled($u->email))
                                <span class="erp-usr-email">{{ $u->email }}</span>
                            @endif
                        </div>

                        <div class="erp-usr-foot">
                            <span class="erp-usr-login">{{ $this->lastLoginLabel($u) }}</span>

                            <div class="erp-usr-actions">
                                <a href="{{ $this->getEditUrl($u) }}" class="erp-usr-btn">Edit</a>
                                @if (! $isSelf && ! $isLastSuper)
                                    <button
                                        type="button"
                                        wire:click="promptToggleStatus({{ $u->id }})"
                                        class="erp-usr-btn {{ $isActive ? 'is-danger' : 'is-success' }}"
                                    >
                                        {{ $isActive ? 'Deactivate' : 'Activate' }}
                                    </button>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>

            @if ($users->hasPages())
                <div class="erp-exp-pagination">
                    {{ $users->links() }}
                </div>
            @endif
        @endif

        {{-- Activate / Deactivate Confirmation Modal --}}
        @if ($confirmToggleUserId)
            <div class="erp-stk-modal-backdrop" wire:click.self="cancelToggleStatus" role="dialog" aria-modal="true" aria-label="Confirm status change">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">
                            {{ $confirmToggleWillDeactivate ? "Deactivate {$confirmToggleUserName}?" : "Activate {$confirmToggleUserName}?" }}
                        </h2>
                        <button type="button" wire:click="cancelToggleStatus" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>
                    <div class="erp-stk-modal-body">
                        <p style="margin:0;font-size:0.86rem;color:#57534e;line-height:1.5;">
                            @if ($confirmToggleWillDeactivate)
                                {{ $confirmToggleUserName }} will be signed out of all devices immediately and will not be able to log in until reactivated.
                            @else
                                {{ $confirmToggleUserName }} will be able to sign in again immediately.
                            @endif
                        </p>
                    </div>
                    <div class="erp-stk-modal-foot">
                        <button type="button" wire:click="cancelToggleStatus" class="erp-stk-btn-secondary">Cancel</button>
                        <button
                            type="button"
                            wire:click="confirmToggleStatus"
                            wire:loading.attr="disabled"
                            class="erp-stk-btn-primary"
                            style="{{ $confirmToggleWillDeactivate ? 'background:#b91c1c;' : 'background:#047857;' }}"
                        >
                            {{ $confirmToggleWillDeactivate ? 'Deactivate' : 'Activate' }}
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
