@php
    $data = $this->presentedLogs;
    $groups = $data['groups'];
    $staffOptions = $this->staffOptions;
    $categories = \App\Support\ActivityLogPresenter::CATEGORIES;
    $detail = $this->selectedLogDetail;
    $hasFilters = trim($search) !== '' || $categoryFilter !== 'all' || $personFilter !== '' || $dateFilter !== '';
@endphp

<x-filament-panels::page class="erp-activity-page">
    <div style="display:flex;flex-direction:column;gap:12px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <h1 style="margin:0;font-size:1.3rem;font-weight:800;color:#1c1917;">Activity Logs</h1>
            @if ($hasFilters)
                <button type="button" wire:click="clearFilters" style="background:none;border:none;color:#b45309;font-size:0.82rem;font-weight:700;cursor:pointer;">
                    Clear filters
                </button>
            @endif
        </div>

        {{-- Full-width search --}}
        <div style="position:relative;width:100%;">
            <input
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Search by invoice number, name, or action..."
                aria-label="Search activity logs"
                style="width:100%;height:42px;padding:0 14px;border-radius:12px;border:1px solid #d6d3d1;background:#fff;font-size:0.9rem;color:#1c1917;"
            />
        </div>

        {{-- Type Chips --}}
        <div class="erp-v-chips" role="tablist" aria-label="Filter by activity type">
            <button
                type="button"
                role="tab"
                aria-selected="{{ $categoryFilter === 'all' ? 'true' : 'false' }}"
                wire:click="setCategoryFilter('all')"
                class="erp-stk-chip {{ $categoryFilter === 'all' ? 'is-active' : '' }}"
            >
                All
            </button>
            @foreach ($categories as $catKey => $catMeta)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $categoryFilter === $catKey ? 'true' : 'false' }}"
                    wire:click="setCategoryFilter('{{ $catKey }}')"
                    class="erp-stk-chip {{ $categoryFilter === $catKey ? 'is-active' : '' }}"
                >
                    {{ $catMeta['label'] }}
                </button>
            @endforeach
        </div>

        {{-- Person + Date filters --}}
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <select wire:model.live="personFilter" aria-label="Filter by staff member" style="flex:1 1 150px;height:38px;padding:0 10px;border-radius:10px;border:1px solid #d6d3d1;background:#fff;font-size:0.84rem;color:#292524;">
                <option value="">All staff</option>
                @foreach ($staffOptions as $st)
                    <option value="{{ $st->id }}">{{ $st->name }}</option>
                @endforeach
            </select>
            <input
                type="date"
                wire:model.live="dateFilter"
                aria-label="Filter by date"
                style="flex:1 1 140px;height:38px;padding:0 10px;border-radius:10px;border:1px solid #d6d3d1;background:#fff;font-size:0.84rem;color:#292524;"
            />
        </div>

        {{-- Grouped Cards --}}
        @if ($groups === [])
            <div style="padding:36px 20px;border-radius:14px;border:1px solid #e7e5e4;background:#fff;text-align:center;color:#78716c;font-size:0.9rem;">
                No activity logs found for this filter.
            </div>
        @else
            @foreach ($groups as $gKey => $group)
                <section wire:key="act-grp-{{ $gKey }}" style="display:flex;flex-direction:column;gap:8px;">
                    <h2 style="margin:4px 0 0;font-size:0.76rem;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:#78716c;">
                        {{ $group['label'] }}
                    </h2>

                    <div style="display:flex;flex-direction:column;gap:6px;">
                        @foreach ($group['items'] as $item)
                            @php $cm = $item['category_meta']; @endphp
                            <button
                                type="button"
                                wire:key="act-item-{{ $item['id'] }}"
                                wire:click="openDetail({{ $item['id'] }})"
                                style="width:100%;text-align:left;background:#fff;border:1px solid #e7e5e4;border-radius:12px;padding:11px 13px;display:flex;align-items:flex-start;gap:10px;cursor:pointer;"
                            >
                                <span style="flex-shrink:0;display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;background:{{ $cm['bg'] }};color:{{ $cm['fg'] }};border:1px solid {{ $cm['border'] }};font-size:0.72rem;font-weight:800;">
                                    {{ strtoupper(substr($cm['label'], 0, 1)) }}
                                </span>
                                <span style="flex:1;min-width:0;display:flex;flex-direction:column;gap:3px;">
                                    <span style="font-size:0.86rem;font-weight:600;color:#1c1917;line-height:1.35;word-break:break-word;">
                                        {{ $item['sentence'] }}
                                    </span>
                                    <span style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:0.74rem;color:#78716c;">
                                        <span style="padding:1px 7px;border-radius:999px;background:{{ $cm['bg'] }};color:{{ $cm['fg'] }};font-weight:700;">
                                            {{ $cm['label'] }}
                                        </span>
                                        <span>{{ $item['time_short'] }}</span>
                                    </span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                </section>
            @endforeach

            @if ($data['has_more'])
                <div style="text-align:center;margin-top:4px;">
                    <button type="button" wire:click="loadMore" class="erp-stk-btn-secondary">
                        Load older logs
                    </button>
                </div>
            @endif
        @endif

        {{-- Detail Modal --}}
        @if ($detail)
            <div class="erp-stk-modal-backdrop" wire:click.self="closeDetail" role="dialog" aria-modal="true" aria-label="Activity details">
                <div class="erp-stk-modal">
                    <div class="erp-stk-modal-head">
                        <h2 class="erp-stk-modal-title">{{ $detail['action_label'] }}</h2>
                        <button type="button" wire:click="closeDetail" class="erp-stk-modal-close" aria-label="Close">✕</button>
                    </div>
                    <div class="erp-stk-modal-body" style="display:flex;flex-direction:column;gap:10px;font-size:0.86rem;color:#292524;">
                        <div><strong>Who:</strong> {{ $detail['actor'] }}</div>
                        <div><strong>When:</strong> {{ $detail['time_full'] }} (Asia/Dhaka)</div>
                        <div><strong>Category:</strong> {{ $detail['category_meta']['label'] }}</div>
                        <div style="padding:10px 12px;border-radius:10px;background:#fafaf9;border:1px solid #e7e5e4;line-height:1.45;word-break:break-word;">
                            {{ $detail['raw_summary'] ?: $detail['sentence'] }}
                        </div>
                    </div>
                    <div class="erp-stk-modal-foot">
                        @if ($detail['order_url'])
                            <a href="{{ $detail['order_url'] }}" class="erp-stk-btn-primary" style="text-decoration:none;">
                                Open Order
                            </a>
                        @endif
                        <button type="button" wire:click="closeDetail" class="erp-stk-btn-secondary">Close</button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
