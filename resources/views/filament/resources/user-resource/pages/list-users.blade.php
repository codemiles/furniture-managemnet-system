@php
    $users = $this->getUsers();
    $counts = $this->getSummaryCounts();
    $roles = \App\Enums\UserRole::cases();
    $hasFilters = trim($search) !== '' || $roleFilter !== '' || $statusFilter !== '';
    $currentUserId = auth()->id();
    $pushCounts = $this->getPushDeviceCounts($users->pluck('id')->all());
@endphp

<x-filament-panels::page class="erp-users-page">
    <div
        class="erp-usr-shell"
        x-data="{ openMenuId: null }"
        x-on:keydown.escape.window="openMenuId = null"
    >
        {{-- Header --}}
        <div class="erp-usr-header">
            <h1 class="erp-usr-title">Users</h1>
            <a href="{{ $this->getCreateUrl() }}" class="erp-exp-add-btn">
                <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                </svg>
                <span>Add user</span>
            </a>
        </div>

        {{-- Summary chips (same style as Orders status chips — tap to filter) --}}
        <div class="erp-usr-summary-chips" role="tablist" aria-label="Filter users by status">
            @foreach ([
                '' => ['label' => 'All', 'count' => $counts['all']],
                'active' => ['label' => 'Active', 'count' => $counts['active']],
                'inactive' => ['label' => 'Inactive', 'count' => $counts['inactive']],
            ] as $stKey => $stMeta)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $statusFilter === $stKey ? 'true' : 'false' }}"
                    wire:click="setStatusFilter('{{ $stKey }}')"
                    class="erp-stk-chip {{ $statusFilter === $stKey ? 'is-active' : '' }}"
                >
                    <span>{{ $stMeta['label'] }}</span>
                    <span class="erp-stk-chip-count">{{ $stMeta['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- Search + Role Filter --}}
        <div class="erp-usr-toolbar">
            <div class="erp-exp-search-wrap" style="flex:1 1 200px;">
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

            <select wire:model.live="roleFilter" aria-label="Filter by role" class="erp-usr-select">
                <option value="">All roles</option>
                @foreach ($roles as $r)
                    <option value="{{ $r->value }}">{{ $r->label() }}</option>
                @endforeach
            </select>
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
                        $canToggle = ! $isSelf && ! $isLastSuper;
                        $avatar = $u->getFilamentAvatarUrl();
                        $editUrl = $this->getEditUrl($u);
                        $resetUrl = $this->getResetPasswordUrl($u);
                        $telHref = $this->telUrl($u->phone);
                        $waHref = $this->whatsappUrl($u->phone);
                        $pushCount = $pushCounts !== null ? ($pushCounts[$u->id] ?? 0) : null;
                    @endphp
                    <article
                        class="erp-usr-card is-tappable {{ $isActive ? '' : 'is-inactive' }}"
                        role="listitem"
                        wire:key="usr-card-{{ $u->id }}"
                        @click="if (!$event.target.closest('a, button, .erp-usr-menu-wrap')) { window.location = @js($editUrl); }"
                    >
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
                                    <a href="{{ $editUrl }}" class="erp-usr-name">{{ $u->name }}</a>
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

                            {{-- Clean ⋮ menu (Edit, Reset password, Activate/Deactivate) --}}
                            <div class="erp-usr-menu-wrap" x-on:click.outside="if (openMenuId === {{ $u->id }}) openMenuId = null">
                                <button
                                    type="button"
                                    class="erp-usr-kebab-btn"
                                    x-on:click.stop="openMenuId = openMenuId === {{ $u->id }} ? null : {{ $u->id }}"
                                    aria-label="Actions for {{ $u->name }}"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                                    </svg>
                                </button>
                                <div
                                    x-show="openMenuId === {{ $u->id }}"
                                    x-cloak
                                    x-transition.opacity.duration.100ms
                                    class="erp-usr-dropdown"
                                    role="menu"
                                >
                                    <a href="{{ $editUrl }}" class="erp-usr-dropdown-item" role="menuitem">Edit</a>
                                    <a href="{{ $resetUrl }}" class="erp-usr-dropdown-item" role="menuitem">Reset password</a>
                                    @if ($canToggle)
                                        <button
                                            type="button"
                                            role="menuitem"
                                            wire:click.stop="promptToggleStatus({{ $u->id }})"
                                            x-on:click="openMenuId = null"
                                            class="erp-usr-dropdown-item {{ $isActive ? 'is-danger' : 'is-success' }}"
                                        >
                                            {{ $isActive ? 'Deactivate' : 'Activate' }}
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="erp-usr-contact-row">
                            <div class="erp-usr-contact" style="display:flex;flex-direction:column;gap:2px;min-width:0;flex:1;">
                                @if (filled($u->phone))
                                    <span class="erp-usr-phone-text">{{ $u->phone }}</span>
                                @endif
                                @if (filled($u->email))
                                    <span class="erp-usr-email" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">{{ $u->email }}</span>
                                @endif
                            </div>

                            @if ($telHref || $waHref)
                                <div class="erp-usr-quick-contact">
                                    @if ($telHref)
                                        <a href="{{ $telHref }}" class="erp-usr-round-btn is-call" title="Call {{ $u->phone }}" aria-label="Call {{ $u->name }}">
                                            <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.9" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                            </svg>
                                        </a>
                                    @endif
                                    @if ($waHref)
                                        <a href="{{ $waHref }}" target="_blank" rel="noopener noreferrer" class="erp-usr-round-btn is-wa" title="WhatsApp {{ $u->phone }}" aria-label="WhatsApp {{ $u->name }}">
                                            <svg width="16" height="16" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                                <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2Zm5.76 14.01c-.24.68-1.41 1.3-1.95 1.38-.5.08-1.13.11-1.83-.11-.42-.13-.96-.31-1.65-.61-2.9-1.25-4.79-4.18-4.94-4.38-.14-.2-1.18-1.57-1.18-2.99 0-1.42.74-2.12 1.01-2.41.26-.29.58-.36.77-.36h.56c.18 0 .42-.07.66.5.24.58.82 2 .89 2.14.07.15.12.32.02.51-.09.2-.14.32-.29.49-.14.17-.3.38-.43.51-.14.14-.29.3-.12.59.17.29.74 1.22 1.59 1.98 1.09.97 2.01 1.27 2.3 1.42.29.14.46.12.63-.07.17-.2.72-.84.91-1.13.19-.29.38-.24.64-.14.26.1 1.68.79 1.97.94.29.14.48.22.55.34.07.12.07.7-.17 1.38Z" />
                                            </svg>
                                        </a>
                                    @endif
                                </div>
                            @endif
                        </div>

                        <div class="erp-usr-foot">
                            <span class="erp-usr-login">Last login: {{ $this->lastLoginLabel($u) }}</span>
                            @if ($pushCount !== null)
                                <span class="erp-usr-push-meta" style="color:{{ $pushCount > 0 ? '#047857' : '#78716c' }};font-weight:700;">
                                    Phone alerts: {{ $pushCount > 0 ? 'On' : 'Off' }}
                                </span>
                            @endif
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
