@php
    $summary = $this->getFilteredSummary();
    $expenses = $this->getExpenses();
    $canAdd = $this->canAddExpense();
    $hasFilters = $this->hasActiveFilters();
@endphp

<x-filament-panels::page class="erp-expenses-page">
    <div class="erp-exp-shell">
        {{-- 1. Header --}}
        <div class="erp-exp-header">
            <h1 class="erp-exp-title">Petty Cash / Expenses</h1>

            @if ($canAdd)
                <a href="{{ $this->getCreateUrl() }}" class="erp-exp-add-btn">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    <span>Add expense</span>
                </a>
            @endif
        </div>

        {{-- 2. Current-filter total bar --}}
        <div class="erp-exp-summary-bar" aria-label="Filtered expense total">
            <div class="erp-exp-summary-main">
                <span class="erp-exp-summary-label">
                    @if ($periodChip === 'today')
                        Today's total
                    @elseif ($periodChip === 'month')
                        This month's total
                    @else
                        Filtered total
                    @endif
                </span>
                <span class="erp-exp-summary-amount erp-money">৳ {{ number_format($summary['total_amount'], 0) }}</span>
            </div>
            <span class="erp-exp-summary-count">
                {{ $summary['count'] }} {{ \Illuminate\Support\Str::plural('entry', $summary['count']) }}
            </span>
        </div>

        {{-- 3. Full-width search box --}}
        <div class="erp-exp-search-wrap">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="erp-exp-search-icon" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Search category, note, or staff..."
                aria-label="Search expenses"
                class="erp-exp-search-input"
            />
            @if (trim($search) !== '')
                <button
                    type="button"
                    wire:click="$set('search', '')"
                    class="erp-exp-search-clear"
                    aria-label="Clear search"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            @endif
        </div>

        {{-- 4. Period filter chips --}}
        <div class="erp-exp-chips" role="tablist" aria-label="Filter expenses by date">
            @foreach (['all' => 'All', 'today' => 'Today', 'month' => 'This month'] as $chipKey => $chipLabel)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $periodChip === $chipKey ? 'true' : 'false' }}"
                    wire:click="setPeriodChip('{{ $chipKey }}')"
                    class="erp-exp-chip {{ $periodChip === $chipKey ? 'is-active' : '' }}"
                >
                    {{ $chipLabel }}
                </button>
            @endforeach
        </div>

        {{-- 5. Empty State / Mobile Cards / Desktop Table --}}
        @if ($expenses->count() === 0)
            <div class="erp-exp-empty">
                <div class="erp-exp-empty-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0c1.1.128 1.907 1.077 1.907 2.185Z" />
                    </svg>
                </div>
                @if ($hasFilters)
                    <p class="erp-exp-empty-title">No expenses match your filter</p>
                    <p class="erp-exp-empty-sub">Try clearing the search or choosing another period.</p>
                    <button type="button" wire:click="clearFilters" class="erp-exp-empty-btn-secondary">Clear filters</button>
                @else
                    <p class="erp-exp-empty-title">No petty cash expenses yet</p>
                    <p class="erp-exp-empty-sub">Daily showroom expenses like tea, transport, or utilities will appear here.</p>
                    @if ($canAdd)
                        <a href="{{ $this->getCreateUrl() }}" class="erp-exp-empty-btn">Add expense</a>
                    @endif
                @endif
            </div>
        @else
            {{-- Mobile & Tablet (< 1024px): Clean cards --}}
            <div class="erp-exp-mobile-list" role="list">
                @foreach ($expenses as $expense)
                    <article class="erp-exp-card" role="listitem" wire:key="exp-card-{{ $expense->id }}">
                        <div class="erp-exp-card-top">
                            <span class="erp-exp-amount erp-money">৳ {{ number_format((float) $expense->amount, 0) }}</span>
                            <span class="erp-exp-cat-chip">{{ $expense->expense_head }}</span>
                        </div>

                        @if (filled($expense->notes))
                            <p class="erp-exp-note">{{ $expense->notes }}</p>
                        @endif

                        <div class="erp-exp-card-meta">
                            <span>{{ $expense->expense_date ? $expense->expense_date->format('d M Y') : '—' }}</span>
                            @if ($expense->showroomManager?->name)
                                <span aria-hidden="true">·</span>
                                <span>by {{ $expense->showroomManager->name }}</span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>

            {{-- Desktop (>= 1024px): Clean table --}}
            <div class="erp-exp-desktop-table-wrap">
                <table class="erp-exp-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Category</th>
                            <th>Note</th>
                            <th>Added by</th>
                            <th class="is-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($expenses as $expense)
                            <tr wire:key="exp-tr-{{ $expense->id }}">
                                <td class="erp-exp-td-date">{{ $expense->expense_date ? $expense->expense_date->format('d M Y') : '—' }}</td>
                                <td><span class="erp-exp-cat-chip">{{ $expense->expense_head }}</span></td>
                                <td class="erp-exp-td-note">{{ filled($expense->notes) ? $expense->notes : '—' }}</td>
                                <td class="erp-exp-td-staff">{{ $expense->showroomManager?->name ?? '—' }}</td>
                                <td class="is-right erp-exp-td-amount erp-money">৳ {{ number_format((float) $expense->amount, 0) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($expenses->hasPages())
                <div class="erp-exp-pagination">
                    {{ $expenses->links() }}
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
