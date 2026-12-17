<x-filament-panels::page>
    @php
        $allowedModes = $this->allowedModes;
        $activeMode = $this->activeMode;
        $activePreset = (string) ($this->data['preset'] ?? 'this_month');
        $result = $this->queryResult;
        $mode = $result['mode'] ?? 'product';
        $range = $result['range'] ?? [];
        $summary = $result['summary'] ?? [];
        $rows = $result['rows'] ?? [];

        $statusBadgeClass = function (?string $statusValue): string {
            return match ($statusValue) {
                'delivered' => 'is-delivered',
                'pending_approval', 'correction_needed' => 'is-pending',
                'order_approved', 'in_production', 'production_done', 'polish_running' => 'is-production',
                'ready_to_delivery' => 'is-ready',
                'cancelled' => 'is-cancelled',
                default => '',
            };
        };

        $modeShortLabels = [
            'product' => 'Product / Model',
            'cash' => 'Cash & Collection',
            'customer' => 'Customer',
            'delivery' => 'Delivery & Status',
            'expense' => 'Expense & Net Cash',
        ];

        $presetChips = [
            'today' => 'Today',
            'this_week' => 'Week',
            'this_month' => 'Month',
            'all_time' => 'All',
        ];
    @endphp

    <div
        class="erp-query-stack"
        x-data="{
            activeTab: @js($activeMode),
            activePreset: @js($activePreset),
        }"
        x-effect="activeTab = @js($activeMode); activePreset = @js($activePreset);"
    >
        {{-- 1-Tap Optimistic Segmented Mode Switcher --}}
        <div class="erp-query-tabs-wrap">
            <div class="erp-query-tabs-scroll" role="tablist" aria-label="Query Mode">
                @foreach ($allowedModes as $modeKey => $modeLabel)
                    <button
                        type="button"
                        role="tab"
                        x-bind:aria-selected="activeTab === '{{ $modeKey }}' ? 'true' : 'false'"
                        x-on:click="activeTab = '{{ $modeKey }}'; $wire.switchMode('{{ $modeKey }}')"
                        x-bind:class="activeTab === '{{ $modeKey }}' ? 'is-active' : ''"
                        class="erp-query-tab-btn {{ $activeMode === $modeKey ? 'is-active' : '' }}"
                    >
                        @if ($modeKey === 'product')
                            <svg class="erp-query-tab-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
                        @elseif ($modeKey === 'cash')
                            <svg class="erp-query-tab-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" /></svg>
                        @elseif ($modeKey === 'customer')
                            <svg class="erp-query-tab-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" /></svg>
                        @elseif ($modeKey === 'delivery')
                            <svg class="erp-query-tab-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" /></svg>
                        @else
                            <svg class="erp-query-tab-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" /></svg>
                        @endif
                        <span>{{ $modeShortLabels[$modeKey] ?? $modeLabel }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        {{-- Smooth Top Loading Shimmer --}}
        <div class="erp-query-loader-track" aria-hidden="true">
            <div class="erp-query-loader-bar" wire:loading wire:target="switchMode,setPreset,resetFilters,data"></div>
        </div>

        {{-- Focused Filter Bar --}}
        <div>
            {{ $this->form }}
        </div>

        {{-- Smoothly Transitioned Query Results --}}
        <div
            wire:key="query-panel-{{ $mode }}"
            wire:loading.class="is-fetching"
            wire:target="switchMode,setPreset,resetFilters,data"
            class="erp-query-results-shell"
        >
            {{-- Context Strip + Quick Date Chips --}}
            <div class="erp-query-context-bar">
                <div>
                    <div class="erp-query-context-title">
                        @if ($mode === 'product')
                            @if (! empty($result['selected_product']))
                                {{ $result['selected_product']['model_code'] }} — {{ $result['selected_product']['model_name'] }}
                            @elseif (! empty($result['category']))
                                Category: {{ $result['category'] }}
                            @else
                                All Models Overview
                            @endif
                        @elseif ($mode === 'cash')
                            Cash &amp; Payment Collection Summary
                        @elseif ($mode === 'customer')
                            @if (! empty($result['customer']))
                                {{ $result['customer']['full_name'] }} · {{ $result['customer']['primary_phone'] }}
                            @else
                                Customer History Lookup
                            @endif
                        @elseif ($mode === 'delivery')
                            Delivery Schedule &amp; Status
                        @elseif ($mode === 'expense')
                            Expenses &amp; Net Cash Flow
                        @endif
                    </div>
                    <div class="erp-query-context-meta">
                        <span>Asia/Dhaka: {{ $range['from_dhaka'] ?? '—' }} → {{ $range['to_dhaka'] ?? '—' }}</span>
                        @if ($mode === 'product' && ! empty($result['selected_product']['category']))
                            <span class="erp-query-badge">{{ $result['selected_product']['category'] }}</span>
                        @endif
                        @if ($mode === 'customer' && ! empty($result['customer']['customer_code']))
                            <span class="erp-query-badge">{{ $result['customer']['customer_code'] }}</span>
                        @endif
                    </div>
                </div>

                <div class="erp-query-context-actions">
                    <div class="erp-query-chip-group" role="group" aria-label="Quick Period">
                        @foreach ($presetChips as $chipKey => $chipLabel)
                            <button
                                type="button"
                                x-on:click="activePreset = '{{ $chipKey }}'; $wire.setPreset('{{ $chipKey }}')"
                                x-bind:class="activePreset === '{{ $chipKey }}' ? 'is-active' : ''"
                                class="erp-query-chip-btn {{ $activePreset === $chipKey ? 'is-active' : '' }}"
                            >
                                {{ $chipLabel }}
                            </button>
                        @endforeach
                    </div>

                    <x-filament::button wire:click="resetFilters" color="gray" size="sm" icon="heroicon-o-arrow-path">
                        Reset
                    </x-filament::button>
                </div>
            </div>

            {{-- MODE 1: PRODUCT / MODEL QUERY --}}
            @if ($mode === 'product')
                @php
                    $collectedNum = (float) ($summary['model_collected'] ?? 0);
                    $dueNum = (float) ($summary['model_due'] ?? 0);
                    $totalDenom = $collectedNum + $dueNum;
                    $collectPct = $totalDenom > 0 ? round(($collectedNum / $totalDenom) * 100, 1) : 0;
                @endphp

                <div class="erp-query-grid-3">
                    <div class="erp-query-card is-hero">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Collected (উঠেছে)</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value is-emerald">BDT {{ number_format($collectedNum, 2) }}</div>
                        <div class="erp-query-progress-track">
                            <div class="erp-query-progress-fill" style="width: {{ min(100, $collectPct) }}%"></div>
                        </div>
                        <div class="erp-query-card-sub">{{ $collectPct }}% collected from this model</div>
                    </div>

                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Model Order Value</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['model_sales_value'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Active &amp; delivered orders value</div>
                    </div>

                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Remaining Due (বকেয়া)</span>
                            <span class="erp-query-card-dot is-rose"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format($dueNum, 2) }}</div>
                        <div class="erp-query-card-sub">Pending collection on delivery</div>
                    </div>
                </div>

                <div class="erp-query-grid-4">
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Total Ordered</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['total_qty'] ?? 0 }} pcs</div>
                        <div class="erp-query-card-sub">{{ $summary['total_orders'] ?? 0 }} order(s) মোট</div>
                    </div>

                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">In Production</span>
                            <span class="erp-query-card-dot is-sky"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['in_production_qty'] ?? 0 }} pcs</div>
                        <div class="erp-query-card-sub">{{ $summary['in_production_orders'] ?? 0 }} factory / polish</div>
                    </div>

                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Delivered</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['delivered_qty'] ?? 0 }} pcs</div>
                        <div class="erp-query-card-sub">{{ $summary['delivered_orders'] ?? 0 }} delivered · {{ $summary['ready_qty'] ?? 0 }} ready</div>
                    </div>

                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Pending / Cancelled</span>
                            <span class="erp-query-card-dot is-rose"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['pending_qty'] ?? 0 }} / {{ $summary['cancelled_qty'] ?? 0 }} pcs</div>
                        <div class="erp-query-card-sub">{{ $summary['pending_orders'] ?? 0 }} pending · {{ $summary['cancelled_orders'] ?? 0 }} cancelled</div>
                    </div>
                </div>

                <div class="erp-query-table-wrap">
                    <div class="erp-query-section-head">
                        <span class="erp-query-section-title">Matching Orders</span>
                        <span class="erp-query-section-count">{{ count($rows) }} record(s)</span>
                    </div>

                    @if (count($rows) === 0)
                        <div class="erp-query-empty">No matching orders found for this selection and period.</div>
                    @else
                        <div class="erp-query-table-scroll">
                            <table class="erp-query-table">
                                <thead>
                                    <tr>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Model</th>
                                        <th class="erp-query-num">Qty</th>
                                        <th class="erp-query-num">Model Value</th>
                                        <th class="erp-query-num">Collected</th>
                                        <th class="erp-query-num">Due</th>
                                        <th>Status</th>
                                        <th>Delivery</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr class="erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                            <td>
                                                <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                                <div class="text-xs text-stone-500">{{ $row['created_dhaka'] }}</div>
                                            </td>
                                            <td>
                                                <div class="font-medium">{{ $row['customer_name'] }}</div>
                                                <div class="text-xs text-stone-500">{{ $row['customer_phone'] }}</div>
                                            </td>
                                            <td><span class="erp-query-badge">{{ $row['model_codes'] }}</span></td>
                                            <td class="erp-query-num font-semibold">{{ $row['qty'] }}</td>
                                            <td class="erp-query-num">BDT {{ number_format((float) $row['model_value'], 2) }}</td>
                                            <td class="erp-query-num font-semibold" style="color: #047857;">
                                                BDT {{ number_format((float) $row['collected'], 2) }}
                                                @if ($row['is_multi_model'])
                                                    <div class="text-xs text-stone-500">model share</div>
                                                @endif
                                            </td>
                                            <td class="erp-query-num">BDT {{ number_format((float) $row['due'], 2) }}</td>
                                            <td>
                                                <span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">
                                                    {{ $row['status'] }}
                                                </span>
                                            </td>
                                            <td style="white-space: nowrap;">{{ $row['delivery_date'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="erp-query-mobile-list">
                            @foreach ($rows as $row)
                                <div class="erp-query-mobile-item erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                    <div class="erp-query-mobile-row">
                                        <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                        <span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">{{ $row['status'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs text-stone-500">
                                        <span>{{ $row['customer_name'] }} · {{ $row['customer_phone'] }}</span>
                                        <span class="erp-query-badge">{{ $row['model_codes'] }} ×{{ $row['qty'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-metrics">
                                        <div>
                                            <div class="text-stone-500">Value</div>
                                            <div class="font-semibold">BDT {{ number_format((float) $row['model_value'], 0) }}</div>
                                        </div>
                                        <div>
                                            <div class="text-stone-500">Collected</div>
                                            <div class="font-semibold" style="color: #047857;">BDT {{ number_format((float) $row['collected'], 0) }}</div>
                                        </div>
                                        <div>
                                            <div class="text-stone-500">Due</div>
                                            <div class="font-semibold">BDT {{ number_format((float) $row['due'], 0) }}</div>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            {{-- MODE 2: CASH & COLLECTION QUERY (Admin & Showroom Only) --}}
            @elseif ($mode === 'cash')
                <div class="erp-query-grid-4">
                    <div class="erp-query-card is-hero">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Total Verified Collection</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value is-emerald">BDT {{ number_format((float) ($summary['total_collected'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">{{ $summary['transaction_count'] ?? 0 }} verified payment(s)</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Cash</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['channels']['cash'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Advance total: BDT {{ number_format((float) ($summary['advance_total'] ?? 0), 2) }}</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">bKash / Nagad</span>
                            <span class="erp-query-card-dot is-sky"></span>
                        </div>
                        <div class="erp-query-card-value">
                            BDT {{ number_format((float) ($summary['channels']['bkash'] ?? 0) + (float) ($summary['channels']['nagad'] ?? 0), 2) }}
                        </div>
                        <div class="erp-query-card-sub">
                            bKash {{ number_format((float) ($summary['channels']['bkash'] ?? 0), 0) }} · Nagad {{ number_format((float) ($summary['channels']['nagad'] ?? 0), 0) }}
                        </div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Bank Transfer</span>
                            <span class="erp-query-card-dot"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['channels']['bank'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Due collected: BDT {{ number_format((float) ($summary['due_total'] ?? 0), 2) }}</div>
                    </div>
                </div>

                <div class="erp-query-table-wrap">
                    <div class="erp-query-section-head">
                        <span class="erp-query-section-title">Payment Transactions</span>
                        <span class="erp-query-section-count">{{ count($rows) }} transaction(s)</span>
                    </div>

                    @if (count($rows) === 0)
                        <div class="erp-query-empty">No verified payments found for this filter &amp; period.</div>
                    @else
                        <div class="erp-query-table-scroll">
                            <table class="erp-query-table">
                                <thead>
                                    <tr>
                                        <th>Time (Dhaka)</th>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Type</th>
                                        <th>Channel</th>
                                        <th>Ref / TrxID</th>
                                        <th class="erp-query-num">Amount</th>
                                        <th>Collected By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr @if ($row['url']) class="erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;" @endif>
                                            <td style="white-space: nowrap;">{{ $row['paid_at_dhaka'] }}</td>
                                            <td>
                                                @if ($row['url'])
                                                    <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                                @else
                                                    {{ $row['invoice_no'] }}
                                                @endif
                                            </td>
                                            <td>{{ $row['customer_name'] }}</td>
                                            <td><span class="erp-query-badge">{{ $row['transaction_type'] }}</span></td>
                                            <td><span class="erp-query-badge">{{ $row['payment_method'] }}</span></td>
                                            <td>{{ $row['reference_note'] }}</td>
                                            <td class="erp-query-num font-semibold" style="color: #047857;">BDT {{ number_format((float) $row['amount'], 2) }}</td>
                                            <td>{{ $row['recorded_by'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="erp-query-mobile-list">
                            @foreach ($rows as $row)
                                <div class="erp-query-mobile-item {{ $row['url'] ? 'erp-query-row-clickable' : '' }}" @if ($row['url']) data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;" @endif>
                                    <div class="erp-query-mobile-row">
                                        @if ($row['url'])
                                            <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                        @else
                                            <span class="font-bold">{{ $row['invoice_no'] }}</span>
                                        @endif
                                        <span class="font-bold" style="color: #047857;">BDT {{ number_format((float) $row['amount'], 2) }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs text-stone-500">
                                        <span>{{ $row['customer_name'] }}</span>
                                        <span>{{ $row['payment_method'] }} · {{ $row['transaction_type'] }}</span>
                                    </div>
                                    <div class="text-xs text-stone-500">{{ $row['paid_at_dhaka'] }} · {{ $row['recorded_by'] }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            {{-- MODE 3: CUSTOMER QUERY --}}
            @elseif ($mode === 'customer')
                <div class="erp-query-grid-4">
                    <div class="erp-query-card is-hero">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Customer Orders</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['total_orders'] ?? 0 }}</div>
                        <div class="erp-query-card-sub">{{ $summary['delivered_orders'] ?? 0 }} delivered · {{ $summary['active_orders'] ?? 0 }} active</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Total Billed</span>
                            <span class="erp-query-card-dot"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['total_billed'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">{{ $summary['cancelled_orders'] ?? 0 }} cancelled excluded</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Verified Paid</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value is-emerald">BDT {{ number_format((float) ($summary['total_paid'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Advance + due payments</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Remaining Due</span>
                            <span class="erp-query-card-dot is-rose"></span>
                        </div>
                        <div class="erp-query-card-value {{ (float) ($summary['total_due'] ?? 0) > 0 ? 'is-rose' : '' }}">BDT {{ number_format((float) ($summary['total_due'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Outstanding balance</div>
                    </div>
                </div>

                <div class="erp-query-table-wrap">
                    <div class="erp-query-section-head">
                        <span class="erp-query-section-title">Customer Order History</span>
                        <span class="erp-query-section-count">{{ count($rows) }} order(s)</span>
                    </div>

                    @if (count($rows) === 0)
                        <div class="erp-query-empty">
                            {{ empty($result['customer']) ? 'Select a customer from the search box above to inspect orders & balance.' : 'No orders found for this customer in this period.' }}
                        </div>
                    @else
                        <div class="erp-query-table-scroll">
                            <table class="erp-query-table">
                                <thead>
                                    <tr>
                                        <th>Invoice</th>
                                        <th>Models</th>
                                        <th class="erp-query-num">Grand Total</th>
                                        <th class="erp-query-num">Paid</th>
                                        <th class="erp-query-num">Due</th>
                                        <th>Status</th>
                                        <th>Delivery</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr class="erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                            <td><a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a></td>
                                            <td><span class="erp-query-badge">{{ $row['models'] ?: '—' }}</span></td>
                                            <td class="erp-query-num">BDT {{ number_format((float) $row['grand_total'], 2) }}</td>
                                            <td class="erp-query-num font-semibold" style="color: #047857;">BDT {{ number_format((float) $row['paid'], 2) }}</td>
                                            <td class="erp-query-num">BDT {{ number_format((float) $row['due'], 2) }}</td>
                                            <td><span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">{{ $row['status'] }}</span></td>
                                            <td>{{ $row['delivery_date'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="erp-query-mobile-list">
                            @foreach ($rows as $row)
                                <div class="erp-query-mobile-item erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                    <div class="erp-query-mobile-row">
                                        <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                        <span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">{{ $row['status'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs text-stone-500">
                                        <span>{{ $row['models'] ?: '—' }}</span>
                                        <span>{{ $row['delivery_date'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-metrics">
                                        <div>
                                            <div class="text-stone-500">Total</div>
                                            <div class="font-semibold">BDT {{ number_format((float) $row['grand_total'], 0) }}</div>
                                        </div>
                                        <div>
                                            <div class="text-stone-500">Paid</div>
                                            <div class="font-semibold" style="color: #047857;">BDT {{ number_format((float) $row['paid'], 0) }}</div>
                                        </div>
                                        <div>
                                            <div class="text-stone-500">Due</div>
                                            <div class="font-semibold">BDT {{ number_format((float) $row['due'], 0) }}</div>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            {{-- MODE 4: DELIVERY & STATUS QUERY --}}
            @elseif ($mode === 'delivery')
                <div class="erp-query-grid-4">
                    <div class="erp-query-card is-hero">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Matching Orders</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['matching_orders'] ?? 0 }}</div>
                        <div class="erp-query-card-sub">{{ $summary['delivered_count'] ?? 0 }} already delivered</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Factory Orders</span>
                            <span class="erp-query-card-dot is-sky"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['factory_count'] ?? 0 }}</div>
                        <div class="erp-query-card-sub">Custom factory build</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Showroom Stock</span>
                            <span class="erp-query-card-dot"></span>
                        </div>
                        <div class="erp-query-card-value">{{ $summary['showroom_count'] ?? 0 }}</div>
                        <div class="erp-query-card-sub">Ready from showroom</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Due on Delivery</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value is-emerald">BDT {{ number_format((float) ($summary['pending_due_on_delivery'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Pending collection</div>
                    </div>
                </div>

                <div class="erp-query-table-wrap">
                    <div class="erp-query-section-head">
                        <span class="erp-query-section-title">Delivery Schedule</span>
                        <span class="erp-query-section-count">{{ count($rows) }} order(s)</span>
                    </div>

                    @if (count($rows) === 0)
                        <div class="erp-query-empty">No deliveries match this filter.</div>
                    @else
                        <div class="erp-query-table-scroll">
                            <table class="erp-query-table">
                                <thead>
                                    <tr>
                                        <th>Delivery Date</th>
                                        <th>Invoice</th>
                                        <th>Customer</th>
                                        <th>Models</th>
                                        <th>Source</th>
                                        <th>Status</th>
                                        <th class="erp-query-num">Due</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr class="erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                            <td style="white-space: nowrap;">
                                                <span class="{{ $row['is_overdue'] ? 'font-bold' : 'font-medium' }}" @if ($row['is_overdue']) style="color: #be123c;" @endif>
                                                    {{ $row['delivery_date'] }}
                                                </span>
                                                @if ($row['is_overdue'])
                                                    <div class="text-xs font-bold" style="color: #be123c;">OVERDUE</div>
                                                @endif
                                            </td>
                                            <td><a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a></td>
                                            <td>
                                                <div>{{ $row['customer_name'] }}</div>
                                                <div class="text-xs text-stone-500">{{ $row['customer_phone'] }}</div>
                                            </td>
                                            <td><span class="erp-query-badge">{{ $row['models'] ?: '—' }}</span></td>
                                            <td>{{ $row['source'] }}</td>
                                            <td><span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">{{ $row['status'] }}</span></td>
                                            <td class="erp-query-num">BDT {{ number_format((float) $row['due'], 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="erp-query-mobile-list">
                            @foreach ($rows as $row)
                                <div class="erp-query-mobile-item erp-query-row-clickable" data-url="{{ $row['url'] }}" onclick="if (! event.target.closest('a')) window.location.href = this.dataset.url;">
                                    <div class="erp-query-mobile-row">
                                        <a href="{{ $row['url'] }}" class="erp-query-link">{{ $row['invoice_no'] }}</a>
                                        <span class="erp-query-badge {{ $statusBadgeClass($row['status_value'] ?? null) }}">{{ $row['status'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs text-stone-500">
                                        <span>{{ $row['customer_name'] }} · {{ $row['models'] ?: '—' }}</span>
                                        <span @if ($row['is_overdue']) style="color: #be123c; font-weight: 700;" @endif>{{ $row['delivery_date'] }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs">
                                        <span class="text-stone-500">{{ $row['source'] }}</span>
                                        <span class="font-semibold">Due: BDT {{ number_format((float) $row['due'], 2) }}</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            {{-- MODE 5: EXPENSE & NET CASH QUERY (Admin & Showroom Only) --}}
            @elseif ($mode === 'expense')
                <div class="erp-query-grid-4">
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Verified Collection</span>
                            <span class="erp-query-card-dot is-emerald"></span>
                        </div>
                        <div class="erp-query-card-value is-emerald">BDT {{ number_format((float) ($summary['total_collected'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Total cash inflow</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Total Expenses</span>
                            <span class="erp-query-card-dot is-rose"></span>
                        </div>
                        <div class="erp-query-card-value is-rose">BDT {{ number_format((float) ($summary['total_expenses'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Petty {{ number_format((float) ($summary['petty_cash'] ?? 0), 0) }} · Khata {{ number_format((float) ($summary['khata'] ?? 0), 0) }}</div>
                    </div>
                    <div class="erp-query-card">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Servicing Cost</span>
                            <span class="erp-query-card-dot"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['servicing'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Warranty / repair tickets</div>
                    </div>
                    <div class="erp-query-card is-hero">
                        <div class="erp-query-card-top">
                            <span class="erp-query-card-label">Net Cash Flow</span>
                            <span class="erp-query-card-dot is-amber"></span>
                        </div>
                        <div class="erp-query-card-value">BDT {{ number_format((float) ($summary['net_cash'] ?? 0), 2) }}</div>
                        <div class="erp-query-card-sub">Collection minus expenses</div>
                    </div>
                </div>

                <div class="erp-query-table-wrap">
                    <div class="erp-query-section-head">
                        <span class="erp-query-section-title">Expense Breakdown</span>
                        <span class="erp-query-section-count">{{ count($rows) }} item(s)</span>
                    </div>

                    @if (count($rows) === 0)
                        <div class="erp-query-empty">No expenses recorded in this period.</div>
                    @else
                        <div class="erp-query-table-scroll">
                            <table class="erp-query-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Head / Category</th>
                                        <th>Note</th>
                                        <th class="erp-query-num">Amount</th>
                                        <th>Recorded By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <td style="white-space: nowrap;">{{ $row['date'] }}</td>
                                            <td><span class="erp-query-badge">{{ $row['category'] }}</span></td>
                                            <td>{{ $row['note'] }}</td>
                                            <td class="erp-query-num font-semibold" style="color: #be123c;">BDT {{ number_format((float) $row['amount'], 2) }}</td>
                                            <td>{{ $row['by'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="erp-query-mobile-list">
                            @foreach ($rows as $row)
                                <div class="erp-query-mobile-item">
                                    <div class="erp-query-mobile-row">
                                        <span class="erp-query-badge">{{ $row['category'] }}</span>
                                        <span class="font-bold" style="color: #be123c;">BDT {{ number_format((float) $row['amount'], 2) }}</span>
                                    </div>
                                    <div class="erp-query-mobile-row text-xs text-stone-500">
                                        <span>{{ $row['note'] }}</span>
                                        <span>{{ $row['date'] }}</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif

            @php $pagination = $result['pagination'] ?? null; @endphp
            @if ($pagination && ($pagination['last_page'] ?? 1) > 1)
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:14px;padding:10px 14px;border-radius:12px;border:1px solid #e7e5e4;background:#ffffff;font-size:13px;">
                    <x-filament::button
                        wire:click="previousPage"
                        :disabled="($pagination['page'] ?? 1) <= 1"
                        color="gray"
                        size="sm"
                    >
                        Previous
                    </x-filament::button>
                    <span style="color:#57534e;font-weight:500;">
                        Page {{ $pagination['page'] }} of {{ $pagination['last_page'] }} ({{ number_format($pagination['total']) }} records)
                    </span>
                    <x-filament::button
                        wire:click="nextPage"
                        :disabled="($pagination['page'] ?? 1) >= ($pagination['last_page'] ?? 1)"
                        color="gray"
                        size="sm"
                    >
                        Next
                    </x-filament::button>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
