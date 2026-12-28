@php
    $modeTabs = $this->modeTabs;
    $activeMode = $this->activeMode;
    $result = $this->queryResult;
    $summary = $result['summary'] ?? [];
    $rows = $result['rows'] ?? [];
    $pagination = $result['pagination'] ?? null;
    $activePreset = (string) ($this->data['preset'] ?? 'this_month');
    $activeFilterChips = $this->activeFilterChips;
    $activeFilterCount = $this->activeFilterCount;
    $hasModeFilters = $this->hasModeFilters;
    $totalRecords = (int) ($pagination['total'] ?? count($rows));
    $userId = (int) (auth()->id() ?? 0);
    $allowedModeKeys = array_keys($modeTabs);

    $datePresets = [
        'today' => 'Today',
        'this_week' => 'Week',
        'this_month' => 'Month',
        'all_time' => 'All',
        'custom' => 'Custom',
    ];

    $sectionTitle = match ($activeMode) {
        'cash' => 'Verified Transactions',
        'customer' => 'Customer Orders',
        'delivery' => 'Delivery Schedule',
        'expense' => 'Recorded Expenses',
        default => 'Matching Orders',
    };
@endphp

<x-filament-panels::page class="erp-allin-page">
    <div
        class="erp-allin-shell"
        x-data="{
            menuOpen: false,
            filterSheetOpen: false,
            customDateOpen: false,
            customStart: @js($this->data['start_date'] ?? ''),
            customEnd: @js($this->data['end_date'] ?? ''),
            storageKey: 'erp_allin_mode_' + @js($userId),
            allowedModes: @js($allowedModeKeys),
            init() {
                try {
                    const saved = window.localStorage.getItem(this.storageKey);
                    if (saved && this.allowedModes.includes(saved) && saved !== @js($activeMode)) {
                        this.$wire.switchMode(saved);
                    }
                } catch (e) {}
                this.$nextTick(() => this.scrollActiveTab());
            },
            selectMode(mode) {
                try {
                    window.localStorage.setItem(this.storageKey, mode);
                } catch (e) {}
                this.$wire.switchMode(mode);
                this.$nextTick(() => this.scrollActiveTab());
            },
            scrollActiveTab() {
                const active = this.$refs.modeStrip?.querySelector('[data-active-tab=\'true\']');
                if (active && typeof active.scrollIntoView === 'function') {
                    active.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
                }
            },
            applyCustomDates() {
                this.customDateOpen = false;
                this.$wire.applyCustomRange(this.customStart, this.customEnd);
            },
        }"
        @keydown.escape.window="menuOpen = false; filterSheetOpen = false; customDateOpen = false;"
    >
        {{-- 1. Single-row Header --}}
        <header class="erp-allin-header">
            <h1 class="erp-allin-title">All in Query</h1>

            <div class="erp-allin-menu-wrap" @click.outside="menuOpen = false">
                <button
                    type="button"
                    class="erp-allin-icon-btn"
                    aria-label="More options"
                    :aria-expanded="menuOpen"
                    @click="menuOpen = !menuOpen"
                >
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path d="M10 3a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM10 8.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM11.5 15.5a1.5 1.5 0 1 0-3 0 1.5 1.5 0 0 0 3 0Z" />
                    </svg>
                </button>

                <div x-show="menuOpen" x-cloak class="erp-allin-dropdown" role="menu">
                    <button
                        type="button"
                        class="erp-allin-dropdown-item"
                        role="menuitem"
                        wire:click="resetFilters"
                        @click="menuOpen = false"
                    >
                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M15.312 11.424a5.5 5.5 0 0 1-9.201 2.466l-.312-.311h2.433a.75.75 0 0 0 0-1.5H3.989a.75.75 0 0 0-.75.75v4.242a.75.75 0 0 0 1.5 0v-2.43l.31.31a7 7 0 0 0 11.712-3.138.75.75 0 0 0-1.449-.39Zm1.23-3.723a.75.75 0 0 0 .219-.53V2.929a.75.75 0 0 0-1.5 0V5.36l-.31-.31A7 7 0 0 0 3.239 8.188a.75.75 0 1 0 1.448.389A5.5 5.5 0 0 1 13.89 6.11l.311.31h-2.432a.75.75 0 0 0 0 1.5h4.243a.75.75 0 0 0 .53-.219Z" clip-rule="evenodd" />
                        </svg>
                        <span>Reset all filters</span>
                    </button>
                </div>
            </div>
        </header>

        @if ($this->isPersonalSalesScope)
            <div class="erp-allin-scope-banner" role="note">
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.253a.25.25 0 0 1 .244.304l-.459 2.066A1.75 1.75 0 0 0 10.747 15H11a.75.75 0 0 0 0-1.5h-.253a.25.25 0 0 1-.244-.304l.459-2.066A1.75 1.75 0 0 0 9.253 9H9Z" clip-rule="evenodd" />
                </svg>
                <span>This data query is only for you (<strong>{{ auth()->user()->name }}</strong>) — showing only your own orders.</span>
            </div>
        @endif

        {{-- 2. Mode Tabs (Horizontally scrollable on phone, one row on desktop) --}}
        <nav class="erp-allin-modes" x-ref="modeStrip" aria-label="Query mode">
            @foreach ($modeTabs as $modeKey => $meta)
                @php $isActive = $activeMode === $modeKey; @endphp
                <button
                    type="button"
                    data-active-tab="{{ $isActive ? 'true' : 'false' }}"
                    @click="selectMode('{{ $modeKey }}')"
                    class="erp-allin-mode-tab {{ $isActive ? 'is-active' : '' }}"
                >
                    @switch($meta['icon'])
                        @case('cube')
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m10 2.75 6.25 3.5v7.5L10 17.25l-6.25-3.5v-7.5L10 2.75Zm0 0v7.5m0 0 6.25-3.5M10 10.25 3.75 6.75" />
                            </svg>
                            @break
                        @case('banknotes')
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <rect x="2.5" y="5" width="15" height="10" rx="2" />
                                <circle cx="10" cy="10" r="2.25" />
                            </svg>
                            @break
                        @case('users')
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 16.25v-1a3 3 0 0 0-3-3h-5a3 3 0 0 0-3 3v1M8 9.25a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm8.5 7v-1a3 3 0 0 0-2.25-2.9M12.75 3.35a3 3 0 0 1 0 5.8" />
                            </svg>
                            @break
                        @case('truck')
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 5.25h9.25v7.5H2.5v-7.5Zm9.25 2.5h3.1l2.65 2.75v2.25h-5.75v-5ZM6 15.25a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Zm8.5 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" />
                            </svg>
                            @break
                        @case('receipt')
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 3.25h10v13.5l-2.5-1.5-2.5 1.5-2.5-1.5L5 16.75V3.25Zm2.5 4.25h5m-5 3h5" />
                            </svg>
                            @break
                    @endswitch
                    <span>{{ $meta['label'] }}</span>
                </button>
            @endforeach
        </nav>

        {{-- 3 & 4. Controls Row: Date Chips + Desktop Inline Filters / Phone Filters Trigger --}}
        <section class="erp-allin-controls">
            <div class="erp-allin-controls-top">
                {{-- Single Date Control (Chips + Custom Popover) --}}
                <div class="erp-allin-date-wrap" @click.outside="customDateOpen = false">
                    <div class="erp-allin-date-chips" role="group" aria-label="Date range">
                        @foreach ($datePresets as $presetKey => $presetLabel)
                            @php $isSelected = $activePreset === $presetKey; @endphp
                            @if ($presetKey === 'custom')
                                <button
                                    type="button"
                                    @click="customDateOpen = !customDateOpen"
                                    class="erp-allin-date-chip {{ $isSelected ? 'is-active' : '' }}"
                                >
                                    {{ $presetLabel }}
                                </button>
                            @else
                                <button
                                    type="button"
                                    wire:click="setPreset('{{ $presetKey }}')"
                                    @click="customDateOpen = false"
                                    class="erp-allin-date-chip {{ $isSelected ? 'is-active' : '' }}"
                                >
                                    {{ $presetLabel }}
                                </button>
                            @endif
                        @endforeach
                    </div>

                    {{-- Custom Date Range Popover --}}
                    <div x-show="customDateOpen" x-cloak class="erp-allin-date-popover">
                        <div class="erp-allin-date-popover-grid">
                            <label class="erp-allin-field-label">
                                <span>From</span>
                                <input type="date" x-model="customStart" class="erp-allin-input" />
                            </label>
                            <label class="erp-allin-field-label">
                                <span>To</span>
                                <input type="date" x-model="customEnd" class="erp-allin-input" />
                            </label>
                        </div>
                        <div class="erp-allin-date-popover-actions">
                            <button type="button" class="erp-allin-btn-ghost" @click="customDateOpen = false">Cancel</button>
                            <button type="button" class="erp-allin-btn-primary" @click="applyCustomDates()">Apply</button>
                        </div>
                    </div>
                </div>

                {{-- Phone / Tablet Filters Trigger Button --}}
                @if ($hasModeFilters)
                    <button
                        type="button"
                        class="erp-allin-filter-trigger {{ $activeFilterCount > 0 ? 'has-active' : '' }}"
                        @click="filterSheetOpen = true"
                    >
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.5 5.25h13M6 10h8M8.5 14.75h3" />
                        </svg>
                        <span>Filters</span>
                        @if ($activeFilterCount > 0)
                            <span class="erp-allin-filter-badge">{{ $activeFilterCount }}</span>
                        @endif
                    </button>
                @endif

                {{-- Desktop Inline Filters (visible >= 1024px) --}}
                <div class="erp-allin-desktop-filters">
                    @if ($activeMode === 'product')
                        <input
                            type="search"
                            wire:model.live.debounce.400ms="modelSearch"
                            placeholder="Filter model list..."
                            class="erp-allin-select erp-allin-search-inline"
                            aria-label="Filter model list"
                        />
                        <select wire:model.live="data.product_id" class="erp-allin-select" aria-label="Model">
                            <option value="">All Models</option>
                            @foreach ($this->modelOptions as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <select wire:model.live="data.category" class="erp-allin-select" aria-label="Category">
                            <option value="">All Categories</option>
                            @foreach ($this->categoryOptions as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    @elseif ($activeMode === 'cash')
                        <select wire:model.live="data.payment_method" class="erp-allin-select" aria-label="Payment channel">
                            <option value="">All Channels</option>
                            @foreach ($this->paymentMethodOptions as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <select wire:model.live="data.transaction_type" class="erp-allin-select" aria-label="Payment type">
                            <option value="">All Types</option>
                            @foreach ($this->transactionTypeOptions as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    @elseif ($activeMode === 'customer')
                        <input
                            type="search"
                            wire:model.live.debounce.400ms="customerSearch"
                            placeholder="Search name, phone or ID..."
                            class="erp-allin-select erp-allin-search-inline"
                            aria-label="Search customer"
                        />
                        <select wire:model.live="data.customer_id" class="erp-allin-select erp-allin-select-wide" aria-label="Customer">
                            <option value="">Select Customer...</option>
                            @foreach ($this->customerOptions as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    @elseif ($activeMode === 'delivery')
                        <select wire:model.live="data.status" class="erp-allin-select" aria-label="Order status">
                            <option value="">All Statuses</option>
                            @foreach ($this->deliveryStatusOptions as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <select wire:model.live="data.fulfillment_source" class="erp-allin-select" aria-label="Fulfillment source">
                            <option value="">All Sources</option>
                            @foreach ($this->fulfillmentSourceOptions as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    @endif

                    @if ($activeFilterCount > 0 || $activePreset !== ($activeMode === 'customer' ? 'all_time' : 'this_month'))
                        <button type="button" wire:click="resetFilters" class="erp-allin-reset-link">
                            Reset
                        </button>
                    @endif
                </div>
            </div>

            {{-- Active Date Range Subtitle + Removable Filter Chips --}}
            <div class="erp-allin-meta-row">
                <p class="erp-allin-range-text">{{ $this->formattedRange }}</p>

                @if (count($activeFilterChips) > 0)
                    <div class="erp-allin-active-chips">
                        @foreach ($activeFilterChips as $chip)
                            <button
                                type="button"
                                wire:click="removeFilter('{{ $chip['key'] }}')"
                                class="erp-allin-removable-chip"
                                title="Remove {{ $chip['label'] }}"
                            >
                                <span>{{ $chip['label'] }}</span>
                                <span aria-hidden="true">✕</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        {{-- Loading Skeleton (shown during mode / filter / pagination transitions) --}}
        <div
            wire:loading.flex
            wire:target="switchMode,setPreset,applyCustomRange,removeFilter,clearModeFilters,resetFilters,previousPage,nextPage,data"
            class="erp-allin-skeleton-wrap"
            aria-hidden="true"
        >
            <div class="erp-allin-kpi-grid erp-allin-kpi-grid--4">
                @for ($i = 0; $i < 4; $i++)
                    <div class="erp-allin-kpi erp-allin-skeleton-card">
                        <div class="erp-allin-skel-line erp-allin-skel-sm"></div>
                        <div class="erp-allin-skel-line erp-allin-skel-lg"></div>
                        <div class="erp-allin-skel-line erp-allin-skel-md"></div>
                    </div>
                @endfor
            </div>
            <div class="erp-allin-list-panel">
                @for ($j = 0; $j < 4; $j++)
                    <div class="erp-allin-skel-row">
                        <div class="erp-allin-skel-line erp-allin-skel-md"></div>
                        <div class="erp-allin-skel-line erp-allin-skel-sm"></div>
                    </div>
                @endfor
            </div>
        </div>

        {{-- Live Query Content --}}
        <div
            wire:loading.remove
            wire:target="switchMode,setPreset,applyCustomRange,removeFilter,clearModeFilters,resetFilters,previousPage,nextPage,data"
            class="erp-allin-content"
        >
            {{-- ================= 5. KPI CARDS ================= --}}
            @if ($activeMode === 'product')
                @php
                    $orderTotalVal = $summary['order_total'] ?? '0.00';
                    $collectedVal = $summary['model_collected'] ?? '0.00';
                    $dueVal = $summary['model_due'] ?? '0.00';
                    $collectedPct = $summary['collected_pct'] ?? $this->percentOf($collectedVal, $orderTotalVal);
                    $cancelledHeld = $summary['cancelled_advance_held'] ?? '0.00';
                @endphp
                <section class="erp-allin-kpi-grid erp-allin-kpi-grid--8" aria-label="Model summary">
                    <div class="erp-allin-kpi erp-allin-kpi--hero">
                        <div class="erp-allin-kpi-label">Order Total</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($orderTotalVal) }}</div>
                        @if ($collectedPct !== null)
                            <div class="erp-allin-progress-wrap">
                                <div class="erp-allin-progress-track">
                                    <div class="erp-allin-progress-bar" style="width: {{ $collectedPct }}%;"></div>
                                </div>
                                <span class="erp-allin-progress-text">{{ $collectedPct }}% collected</span>
                            </div>
                        @else
                            <div class="erp-allin-kpi-desc">Active orders · {{ $this->formattedRange }}</div>
                        @endif
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Collected</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($collectedVal) }}</div>
                        <div class="erp-allin-kpi-desc">Verified payments (active orders)</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Due</div>
                        <div class="erp-allin-kpi-value {{ (float) $dueVal > 0 ? 'is-warning' : '' }}">
                            {{ $this->formatMoney($dueVal) }}
                        </div>
                        <div class="erp-allin-kpi-desc">Order Total − Collected</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Model value (items only)</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['model_sales_value'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">Excl. delivery, mattress &amp; discount</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Total Ordered</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['total_qty'] ?? 0) }} pcs</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['total_orders'] ?? 0) }} active orders</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">In Production / Polish</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['in_production_qty'] ?? 0) }} pcs</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['in_production_orders'] ?? 0) }} orders in progress</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Delivered</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['delivered_qty'] ?? 0) }} pcs</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['delivered_orders'] ?? 0) }} delivered · {{ (int) ($summary['ready_orders'] ?? 0) }} ready</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Pending / Cancelled</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['pending_qty'] ?? 0) }} pcs</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['pending_orders'] ?? 0) }} pending · {{ (int) ($summary['cancelled_orders'] ?? 0) }} cancelled</div>
                    </div>
                </section>
                @if (bccomp((string) $cancelledHeld, '0.00', 2) > 0)
                    <p class="erp-allin-range-text" style="margin-top: 0.5rem;">
                        Advance held on cancelled orders: <strong>{{ $this->formatMoney($cancelledHeld) }}</strong> (excluded from totals above)
                    </p>
                @endif
            @elseif ($activeMode === 'cash')
                @php
                    $channels = $summary['channels'] ?? [];
                    $bkashNagad = bcadd((string) ($channels['bkash'] ?? '0.00'), (string) ($channels['nagad'] ?? '0.00'), 2);
                    $advancePct = $this->percentOf($summary['advance_total'] ?? '0', $summary['total_collected'] ?? '0');
                @endphp
                <section class="erp-allin-kpi-grid erp-allin-kpi-grid--4" aria-label="Cash summary">
                    <div class="erp-allin-kpi erp-allin-kpi--hero">
                        <div class="erp-allin-kpi-label">Total Verified Collection</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['total_collected'] ?? 0) }}</div>
                        @if ($advancePct !== null)
                            <div class="erp-allin-progress-wrap">
                                <div class="erp-allin-progress-track">
                                    <div class="erp-allin-progress-bar" style="width: {{ $advancePct }}%;"></div>
                                </div>
                                <span class="erp-allin-progress-text">{{ $advancePct }}% advance · {{ (int) ($summary['transaction_count'] ?? 0) }} entries</span>
                            </div>
                        @else
                            <div class="erp-allin-kpi-desc">{{ (int) ($summary['transaction_count'] ?? 0) }} verified transactions</div>
                        @endif
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Cash</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($channels['cash'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">Showroom cash counter</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">bKash / Nagad</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($bkashNagad) }}</div>
                        <div class="erp-allin-kpi-desc">
                            bKash {{ $this->formatMoney($channels['bkash'] ?? 0) }} · Nagad {{ $this->formatMoney($channels['nagad'] ?? 0) }}
                        </div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Bank Transfer</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($channels['bank'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">
                            Advance {{ $this->formatMoney($summary['advance_total'] ?? 0) }} · Due {{ $this->formatMoney($summary['due_total'] ?? 0) }}
                        </div>
                    </div>
                </section>
            @elseif ($activeMode === 'customer')
                @php
                    $cust = $result['customer'] ?? null;
                    $custPaidPct = $this->percentOf($summary['total_paid'] ?? '0', $summary['total_billed'] ?? '0');
                @endphp
                @if ($cust)
                    <div class="erp-allin-customer-strip">
                        <div class="erp-allin-customer-name">{{ $cust['full_name'] }}</div>
                        <div class="erp-allin-customer-meta">
                            {{ $cust['customer_code'] }} · {{ $cust['primary_phone'] }}@if (! empty($cust['alt_phone'])) · {{ $cust['alt_phone'] }}@endif
                        </div>
                    </div>
                @endif

                <section class="erp-allin-kpi-grid erp-allin-kpi-grid--4" aria-label="Customer summary">
                    <div class="erp-allin-kpi erp-allin-kpi--hero">
                        <div class="erp-allin-kpi-label">Verified Paid</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['total_paid'] ?? 0) }}</div>
                        @if ($custPaidPct !== null)
                            <div class="erp-allin-progress-wrap">
                                <div class="erp-allin-progress-track">
                                    <div class="erp-allin-progress-bar" style="width: {{ $custPaidPct }}%;"></div>
                                </div>
                                <span class="erp-allin-progress-text">{{ $custPaidPct }}% collected</span>
                            </div>
                        @else
                            <div class="erp-allin-kpi-desc">Verified customer payments</div>
                        @endif
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Customer Orders</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['total_orders'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['delivered_orders'] ?? 0) }} delivered · {{ (int) ($summary['active_orders'] ?? 0) }} active</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Total Billed</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['total_billed'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">{{ (int) ($summary['cancelled_orders'] ?? 0) }} cancelled excluded</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Remaining Due</div>
                        <div class="erp-allin-kpi-value {{ (float) ($summary['total_due'] ?? 0) > 0 ? 'is-warning' : '' }}">
                            {{ $this->formatMoney($summary['total_due'] ?? 0) }}
                        </div>
                        <div class="erp-allin-kpi-desc">Payable balance</div>
                    </div>
                </section>
            @elseif ($activeMode === 'delivery')
                @php
                    $deliveredPct = $this->percentOf($summary['delivered_count'] ?? 0, $summary['matching_orders'] ?? 0);
                @endphp
                <section class="erp-allin-kpi-grid erp-allin-kpi-grid--4" aria-label="Delivery summary">
                    <div class="erp-allin-kpi erp-allin-kpi--hero">
                        <div class="erp-allin-kpi-label">Matching Orders</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['matching_orders'] ?? 0) }}</div>
                        @if ($deliveredPct !== null)
                            <div class="erp-allin-progress-wrap">
                                <div class="erp-allin-progress-track">
                                    <div class="erp-allin-progress-bar" style="width: {{ $deliveredPct }}%;"></div>
                                </div>
                                <span class="erp-allin-progress-text">{{ $deliveredPct }}% delivered</span>
                            </div>
                        @else
                            <div class="erp-allin-kpi-desc">{{ (int) ($summary['delivered_count'] ?? 0) }} delivered</div>
                        @endif
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Factory Orders</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['factory_count'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">Production workflow</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Showroom Stock</div>
                        <div class="erp-allin-kpi-value">{{ (int) ($summary['showroom_count'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">Ready showroom stock</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Due on Delivery</div>
                        <div class="erp-allin-kpi-value {{ (float) ($summary['pending_due_on_delivery'] ?? 0) > 0 ? 'is-warning' : '' }}">
                            {{ $this->formatMoney($summary['pending_due_on_delivery'] ?? 0) }}
                        </div>
                        <div class="erp-allin-kpi-desc">Pending collection before handover</div>
                    </div>
                </section>
            @elseif ($activeMode === 'expense')
                @php
                    $isPositiveNet = bccomp((string) ($summary['net_cash'] ?? '0.00'), '0.00', 2) >= 0;
                @endphp
                <section class="erp-allin-kpi-grid erp-allin-kpi-grid--4" aria-label="Expense summary">
                    <div class="erp-allin-kpi erp-allin-kpi--hero">
                        <div class="erp-allin-kpi-label">Net Cash Flow</div>
                        <div class="erp-allin-kpi-value {{ ! $isPositiveNet ? 'is-danger' : '' }}">
                            {{ $this->formatMoney($summary['net_cash'] ?? 0) }}
                        </div>
                        <div class="erp-allin-kpi-desc">Verified collection minus expenses</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Verified Collection</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['total_collected'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">Total inflow in period</div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Total Expenses</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['total_expenses'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">
                            Petty {{ $this->formatMoney($summary['petty_cash'] ?? 0) }} · Khata {{ $this->formatMoney($summary['khata'] ?? 0) }}
                        </div>
                    </div>

                    <div class="erp-allin-kpi">
                        <div class="erp-allin-kpi-label">Servicing Cost</div>
                        <div class="erp-allin-kpi-value">{{ $this->formatMoney($summary['servicing'] ?? 0) }}</div>
                        <div class="erp-allin-kpi-desc">After-sales servicing expense</div>
                    </div>
                </section>
            @endif

            {{-- ================= 6. RESULT LIST ================= --}}
            <section class="erp-allin-list-panel" aria-label="{{ $sectionTitle }}">
                <div class="erp-allin-list-header">
                    <h2 class="erp-allin-list-title">{{ $sectionTitle }}</h2>
                    <span class="erp-allin-list-count">{{ $totalRecords }} {{ $totalRecords === 1 ? 'record' : 'records' }}</span>
                </div>

                @if ($activeMode === 'customer' && empty($result['customer']))
                    <div class="erp-allin-empty">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                        </svg>
                        <p class="erp-allin-empty-title">Select a customer to view orders</p>
                        <p class="erp-allin-empty-sub">Choose a customer by name, phone, or ID.</p>
                        <button type="button" class="erp-allin-btn-primary erp-allin-mobile-only-btn" @click="filterSheetOpen = true">
                            Select Customer
                        </button>
                    </div>
                @elseif (count($rows) === 0)
                    <div class="erp-allin-empty">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                        <p class="erp-allin-empty-title">No results for these filters</p>
                        <button type="button" wire:click="resetFilters" class="erp-allin-btn-secondary">
                            Clear filters
                        </button>
                    </div>
                @else
                    {{-- PHONE & TABLET COMPACT ROWS (< 1024px) --}}
                    <div class="erp-allin-mobile-list">
                        @if ($activeMode === 'product')
                            @foreach ($rows as $row)
                                @php
                                    $dueVal = (float) ($row['due'] ?? 0);
                                    $isCancelled = ($row['status_value'] ?? '') === 'cancelled';
                                    $tone = $this->statusTone((string) ($row['status_value'] ?? ''));
                                @endphp
                                <a href="{{ $row['url'] }}" class="erp-allin-row">
                                    <div class="erp-allin-row-top">
                                        <span class="erp-allin-row-primary">{{ $row['invoice_no'] }} · {{ $row['customer_name'] }}</span>
                                        <span class="erp-allin-row-amount">{{ $this->formatMoney($row['grand_total'] ?? $row['model_value']) }}</span>
                                    </div>
                                    <div class="erp-allin-row-mid">
                                        <span class="erp-allin-row-sub">
                                            {{ $row['model_codes'] }} ×{{ $row['qty'] }} · Model price: {{ $this->formatMoney($row['model_value']) }} · {{ $row['delivery_date'] }}
                                        </span>
                                        <span class="erp-allin-row-due {{ $isCancelled ? 'is-muted' : ($dueVal > 0 ? 'is-warning' : 'is-paid') }}">
                                            @if ($isCancelled)
                                                Cancelled
                                            @elseif ($dueVal > 0)
                                                Due {{ $this->formatMoney($row['due']) }}
                                            @else
                                                All paid ✓
                                            @endif
                                        </span>
                                    </div>
                                    <div class="erp-allin-row-bottom">
                                        <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                        <span class="erp-allin-row-date">Paid {{ $this->formatMoney($row['collected']) }}</span>
                                    </div>
                                </a>
                            @endforeach
                        @elseif ($activeMode === 'cash')
                            @foreach ($rows as $row)
                                <a href="{{ $row['url'] ?: '#' }}" class="erp-allin-row">
                                    <div class="erp-allin-row-top">
                                        <span class="erp-allin-row-primary">{{ $row['invoice_no'] }} · {{ $row['customer_name'] }}</span>
                                        <span class="erp-allin-row-amount is-paid">{{ $this->formatMoney($row['amount']) }}</span>
                                    </div>
                                    <div class="erp-allin-row-mid">
                                        <span class="erp-allin-row-sub">{{ $row['payment_method'] }} · {{ $row['transaction_type'] }}</span>
                                        <span class="erp-allin-row-date">{{ $row['paid_at_dhaka'] }}</span>
                                    </div>
                                    @if ($row['recorded_by'] !== '—' || $row['reference_note'] !== '—')
                                        <div class="erp-allin-row-bottom">
                                            <span class="erp-allin-row-sub">By {{ $row['recorded_by'] }}</span>
                                            @if ($row['reference_note'] !== '—')
                                                <span class="erp-allin-row-sub">{{ $row['reference_note'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </a>
                            @endforeach
                        @elseif ($activeMode === 'customer')
                            @foreach ($rows as $row)
                                @php
                                    $dueVal = (float) ($row['due'] ?? 0);
                                    $isCancelled = ($row['status_value'] ?? '') === 'cancelled';
                                    $tone = $this->statusTone((string) ($row['status_value'] ?? ''));
                                @endphp
                                <a href="{{ $row['url'] }}" class="erp-allin-row">
                                    <div class="erp-allin-row-top">
                                        <span class="erp-allin-row-primary">{{ $row['invoice_no'] }}</span>
                                        <span class="erp-allin-row-amount">{{ $this->formatMoney($row['grand_total']) }}</span>
                                    </div>
                                    <div class="erp-allin-row-mid">
                                        <span class="erp-allin-row-sub">{{ $row['models'] }}</span>
                                        <span class="erp-allin-row-due {{ $isCancelled ? 'is-muted' : ($dueVal > 0 ? 'is-warning' : 'is-paid') }}">
                                            @if ($isCancelled)
                                                Cancelled
                                            @elseif ($dueVal > 0)
                                                Due {{ $this->formatMoney($row['due']) }}
                                            @else
                                                All paid ✓
                                            @endif
                                        </span>
                                    </div>
                                    <div class="erp-allin-row-bottom">
                                        <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                        <span class="erp-allin-row-date">Delivery: {{ $row['delivery_date'] }}</span>
                                    </div>
                                </a>
                            @endforeach
                        @elseif ($activeMode === 'delivery')
                            @foreach ($rows as $row)
                                @php
                                    $dueVal = (float) ($row['due'] ?? 0);
                                    $isCancelled = ($row['status_value'] ?? '') === 'cancelled';
                                    $tone = $this->statusTone((string) ($row['status_value'] ?? ''));
                                @endphp
                                <a href="{{ $row['url'] }}" class="erp-allin-row {{ ! empty($row['is_overdue']) ? 'is-overdue' : '' }}">
                                    <div class="erp-allin-row-top">
                                        <span class="erp-allin-row-primary">{{ $row['invoice_no'] }} · {{ $row['customer_name'] }}</span>
                                        <span class="erp-allin-row-due {{ $isCancelled ? 'is-muted' : ($dueVal > 0 ? 'is-warning' : 'is-paid') }}">
                                            @if ($isCancelled)
                                                Cancelled
                                            @elseif ($dueVal > 0)
                                                Due {{ $this->formatMoney($row['due']) }}
                                            @else
                                                All paid ✓
                                            @endif
                                        </span>
                                    </div>
                                    <div class="erp-allin-row-mid">
                                        <span class="erp-allin-row-sub">{{ $row['models'] }} · {{ $row['source'] }}</span>
                                    </div>
                                    <div class="erp-allin-row-bottom">
                                        <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                        <span class="erp-allin-row-date {{ ! empty($row['is_overdue']) ? 'is-danger' : '' }}">
                                            {{ ! empty($row['is_overdue']) ? 'Overdue · ' : 'Delivery: ' }}{{ $row['delivery_date'] }}
                                        </span>
                                    </div>
                                </a>
                            @endforeach
                        @elseif ($activeMode === 'expense')
                            @foreach ($rows as $row)
                                <div class="erp-allin-row erp-allin-row--static">
                                    <div class="erp-allin-row-top">
                                        <span class="erp-allin-row-primary">{{ $row['category'] }}</span>
                                        <span class="erp-allin-row-amount is-danger">{{ $this->formatMoney($row['amount']) }}</span>
                                    </div>
                                    <div class="erp-allin-row-mid">
                                        <span class="erp-allin-row-sub">{{ $row['note'] }}</span>
                                    </div>
                                    <div class="erp-allin-row-bottom">
                                        <span class="erp-allin-row-sub">By {{ $row['by'] }}</span>
                                        <span class="erp-allin-row-date">{{ $row['date'] }}</span>
                                    </div>
                                </div>
                            @endforeach
                        @endif
                    </div>

                    {{-- DESKTOP TABLE (>= 1024px) --}}
                    <div class="erp-allin-desktop-table-wrap">
                        @if ($activeMode === 'product')
                            <table class="erp-allin-table">
                                <thead>
                                    <tr>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Model</th>
                                        <th class="is-center">Qty</th>
                                        <th class="is-right">Order Total</th>
                                        <th class="is-right">Paid</th>
                                        <th class="is-right">Due</th>
                                        <th>Status</th>
                                        <th>Delivery</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        @php $tone = $this->statusTone((string) ($row['status_value'] ?? '')); @endphp
                                        <tr onclick="window.location='{{ $row['url'] }}'" class="is-clickable">
                                            <td class="is-nowrap">
                                                <a href="{{ $row['url'] }}" class="erp-allin-invoice-link">{{ $row['invoice_no'] }}</a>
                                                <div class="erp-allin-cell-sub">{{ $row['created_dhaka'] }}</div>
                                            </td>
                                            <td>
                                                <div class="erp-allin-cell-main">{{ $row['customer_name'] }}</div>
                                                <div class="erp-allin-cell-sub">{{ $row['customer_phone'] }}</div>
                                            </td>
                                            <td>
                                                <span class="erp-allin-code-tag">{{ $row['model_codes'] }}</span>
                                                @if (! empty($row['is_multi_model']))
                                                    <div class="erp-allin-cell-sub">Proportional share</div>
                                                @endif
                                            </td>
                                            <td class="is-center is-bold">{{ $row['qty'] }}</td>
                                            <td class="is-right is-nowrap">
                                                <div>{{ $this->formatMoney($row['grand_total'] ?? $row['model_value']) }}</div>
                                                <div class="erp-allin-cell-sub">Model price: {{ $this->formatMoney($row['model_value']) }}</div>
                                            </td>
                                            <td class="is-right is-nowrap is-paid">{{ $this->formatMoney($row['collected']) }}</td>
                                            <td class="is-right is-nowrap {{ (float) $row['due'] > 0 ? 'is-warning' : 'is-muted' }}">
                                                {{ $this->formatMoney($row['due']) }}
                                            </td>
                                            <td class="is-nowrap">
                                                <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                            </td>
                                            <td class="is-nowrap">{{ $row['delivery_date'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($activeMode === 'cash')
                            <table class="erp-allin-table">
                                <thead>
                                    <tr>
                                        <th>Date & Time</th>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Type</th>
                                        <th>Channel</th>
                                        <th class="is-right">Amount</th>
                                        <th>Recorded By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr @if ($row['url']) onclick="window.location='{{ $row['url'] }}'" class="is-clickable" @endif>
                                            <td class="is-nowrap">{{ $row['paid_at_dhaka'] }}</td>
                                            <td class="is-nowrap">
                                                @if ($row['url'])
                                                    <a href="{{ $row['url'] }}" class="erp-allin-invoice-link">{{ $row['invoice_no'] }}</a>
                                                @else
                                                    {{ $row['invoice_no'] }}
                                                @endif
                                            </td>
                                            <td>{{ $row['customer_name'] }}</td>
                                            <td class="is-nowrap">{{ $row['transaction_type'] }}</td>
                                            <td class="is-nowrap">
                                                <span class="erp-allin-code-tag">{{ $row['payment_method'] }}</span>
                                            </td>
                                            <td class="is-right is-nowrap is-paid is-bold">{{ $this->formatMoney($row['amount']) }}</td>
                                            <td>{{ $row['recorded_by'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($activeMode === 'customer')
                            <table class="erp-allin-table">
                                <thead>
                                    <tr>
                                        <th>Invoice</th>
                                        <th>Models</th>
                                        <th class="is-right">Grand Total</th>
                                        <th class="is-right">Paid</th>
                                        <th class="is-right">Due</th>
                                        <th>Status</th>
                                        <th>Delivery</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        @php $tone = $this->statusTone((string) ($row['status_value'] ?? '')); @endphp
                                        <tr onclick="window.location='{{ $row['url'] }}'" class="is-clickable">
                                            <td class="is-nowrap">
                                                <a href="{{ $row['url'] }}" class="erp-allin-invoice-link">{{ $row['invoice_no'] }}</a>
                                            </td>
                                            <td>{{ $row['models'] }}</td>
                                            <td class="is-right is-nowrap">{{ $this->formatMoney($row['grand_total']) }}</td>
                                            <td class="is-right is-nowrap is-paid">{{ $this->formatMoney($row['paid']) }}</td>
                                            <td class="is-right is-nowrap {{ (float) $row['due'] > 0 ? 'is-warning' : 'is-muted' }}">
                                                {{ $this->formatMoney($row['due']) }}
                                            </td>
                                            <td class="is-nowrap">
                                                <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                            </td>
                                            <td class="is-nowrap">{{ $row['delivery_date'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($activeMode === 'delivery')
                            <table class="erp-allin-table">
                                <thead>
                                    <tr>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Models</th>
                                        <th>Source</th>
                                        <th>Status</th>
                                        <th>Delivery Date</th>
                                        <th class="is-right">Due</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        @php $tone = $this->statusTone((string) ($row['status_value'] ?? '')); @endphp
                                        <tr onclick="window.location='{{ $row['url'] }}'" class="is-clickable {{ ! empty($row['is_overdue']) ? 'is-overdue-row' : '' }}">
                                            <td class="is-nowrap">
                                                <a href="{{ $row['url'] }}" class="erp-allin-invoice-link">{{ $row['invoice_no'] }}</a>
                                            </td>
                                            <td>
                                                <div class="erp-allin-cell-main">{{ $row['customer_name'] }}</div>
                                                <div class="erp-allin-cell-sub">{{ $row['customer_phone'] }}</div>
                                            </td>
                                            <td>{{ $row['models'] }}</td>
                                            <td class="is-nowrap">{{ $row['source'] }}</td>
                                            <td class="is-nowrap">
                                                <span class="erp-allin-pill is-{{ $tone }}">{{ $row['status'] }}</span>
                                            </td>
                                            <td class="is-nowrap {{ ! empty($row['is_overdue']) ? 'is-danger is-bold' : '' }}">
                                                {{ $row['delivery_date'] }}@if (! empty($row['is_overdue'])) · Overdue @endif
                                            </td>
                                            <td class="is-right is-nowrap {{ (float) $row['due'] > 0 ? 'is-warning' : 'is-muted' }}">
                                                {{ $this->formatMoney($row['due']) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($activeMode === 'expense')
                            <table class="erp-allin-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Category</th>
                                        <th>Note</th>
                                        <th>By</th>
                                        <th class="is-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <td class="is-nowrap">{{ $row['date'] }}</td>
                                            <td class="is-bold">{{ $row['category'] }}</td>
                                            <td>{{ $row['note'] }}</td>
                                            <td class="is-nowrap">{{ $row['by'] }}</td>
                                            <td class="is-right is-nowrap is-danger is-bold">{{ $this->formatMoney($row['amount']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endif
                    </div>

                    {{-- Compact Pagination (hidden when <= 50 / 1 page) --}}
                    @if ($pagination && ($pagination['last_page'] ?? 1) > 1)
                        <div class="erp-allin-pagination">
                            <button
                                type="button"
                                wire:click="previousPage"
                                @disabled(($pagination['page'] ?? 1) <= 1)
                                class="erp-allin-page-btn"
                            >
                                Previous
                            </button>
                            <span class="erp-allin-page-info">
                                Page {{ $pagination['page'] }} of {{ $pagination['last_page'] }}
                            </span>
                            <button
                                type="button"
                                wire:click="nextPage"
                                @disabled(($pagination['page'] ?? 1) >= ($pagination['last_page'] ?? 1))
                                class="erp-allin-page-btn"
                            >
                                Next
                            </button>
                        </div>
                    @endif
                @endif
            </section>
        </div>

        {{-- Phone / Tablet Filters Bottom Sheet --}}
        @if ($hasModeFilters)
            <div x-show="filterSheetOpen" x-cloak class="erp-allin-sheet-backdrop" @click.self="filterSheetOpen = false">
                <div class="erp-allin-sheet" role="dialog" aria-modal="true" aria-label="Filters">
                    <div class="erp-allin-sheet-handle" aria-hidden="true"></div>
                    <div class="erp-allin-sheet-header">
                        <h2>Filters</h2>
                        <button type="button" class="erp-allin-sheet-close" @click="filterSheetOpen = false" aria-label="Close filters">✕</button>
                    </div>

                    <div class="erp-allin-sheet-body">
                        @if ($activeMode === 'product')
                            <label class="erp-allin-sheet-field">
                                <span>Search Model</span>
                                <input
                                    type="search"
                                    wire:model.live.debounce.400ms="modelSearch"
                                    placeholder="Type model code or name..."
                                    class="erp-allin-input"
                                />
                            </label>
                            <label class="erp-allin-sheet-field">
                                <span>Model</span>
                                <select wire:model.live="data.product_id" class="erp-allin-input">
                                    <option value="">All Models</option>
                                    @foreach ($this->modelOptions as $id => $label)
                                        <option value="{{ $id }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-allin-sheet-field">
                                <span>Category</span>
                                <select wire:model.live="data.category" class="erp-allin-input">
                                    <option value="">All Categories</option>
                                    @foreach ($this->categoryOptions as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @elseif ($activeMode === 'cash')
                            <label class="erp-allin-sheet-field">
                                <span>Payment Channel</span>
                                <select wire:model.live="data.payment_method" class="erp-allin-input">
                                    <option value="">All Channels</option>
                                    @foreach ($this->paymentMethodOptions as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-allin-sheet-field">
                                <span>Payment Type</span>
                                <select wire:model.live="data.transaction_type" class="erp-allin-input">
                                    <option value="">All Types</option>
                                    @foreach ($this->transactionTypeOptions as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @elseif ($activeMode === 'customer')
                            <label class="erp-allin-sheet-field">
                                <span>Search Customer</span>
                                <input
                                    type="search"
                                    wire:model.live.debounce.400ms="customerSearch"
                                    placeholder="Name, phone or customer ID..."
                                    class="erp-allin-input"
                                />
                            </label>
                            <label class="erp-allin-sheet-field">
                                <span>Customer</span>
                                <select wire:model.live="data.customer_id" class="erp-allin-input">
                                    <option value="">Select Customer...</option>
                                    @foreach ($this->customerOptions as $id => $label)
                                        <option value="{{ $id }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @elseif ($activeMode === 'delivery')
                            <label class="erp-allin-sheet-field">
                                <span>Order Status</span>
                                <select wire:model.live="data.status" class="erp-allin-input">
                                    <option value="">All Statuses</option>
                                    @foreach ($this->deliveryStatusOptions as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-allin-sheet-field">
                                <span>Fulfillment Source</span>
                                <select wire:model.live="data.fulfillment_source" class="erp-allin-input">
                                    <option value="">All Sources</option>
                                    @foreach ($this->fulfillmentSourceOptions as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    </div>

                    <div class="erp-allin-sheet-footer">
                        <button
                            type="button"
                            class="erp-allin-btn-secondary"
                            wire:click="clearModeFilters"
                            @click="filterSheetOpen = false"
                        >
                            Clear
                        </button>
                        <button
                            type="button"
                            class="erp-allin-btn-primary"
                            @click="filterSheetOpen = false"
                        >
                            Apply
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
