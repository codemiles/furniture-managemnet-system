<?php

namespace App\Filament\Resources\ShowroomExpenseResource\Pages;

use App\Filament\Resources\ShowroomExpenseResource;
use App\Models\ShowroomExpense;
use App\Support\ErpDate;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListShowroomExpenses extends ListRecords
{
    protected static string $resource = ShowroomExpenseResource::class;

    protected static string $view = 'filament.resources.showroom-expense-resource.pages.list-showroom-expenses';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $periodChip = 'all';

    public function getTitle(): string
    {
        return 'Petty Cash / Expenses';
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setPeriodChip(string $chip): void
    {
        $allowed = ['all', 'today', 'month'];
        $this->periodChip = in_array($chip, $allowed, true) ? $chip : 'all';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->periodChip = 'all';
        $this->resetPage();
    }

    public function canAddExpense(): bool
    {
        return ShowroomExpenseResource::canCreate();
    }

    public function getCreateUrl(): string
    {
        return ShowroomExpenseResource::getUrl('create');
    }

    public function hasActiveFilters(): bool
    {
        return trim($this->search) !== '' || $this->periodChip !== 'all';
    }

    /**
     * @return array{total_amount: float, count: int}
     */
    public function getFilteredSummary(): array
    {
        $query = $this->buildFilteredQuery();

        $row = (clone $query)
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(amount), 0) as total_amount')
            ->first();

        return [
            'total_amount' => (float) ($row?->total_amount ?? 0),
            'count' => (int) ($row?->total_count ?? 0),
        ];
    }

    public function getExpenses(): LengthAwarePaginator
    {
        return $this->buildFilteredQuery()
            ->with('showroomManager:id,name')
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(30);
    }

    protected function buildFilteredQuery(): Builder
    {
        $query = ShowroomExpense::query();

        $nowDhaka = ErpDate::nowDhaka();
        if ($this->periodChip === 'today') {
            $query->whereDate('expense_date', $nowDhaka->toDateString());
        } elseif ($this->periodChip === 'month') {
            $query->whereBetween('expense_date', [
                $nowDhaka->copy()->startOfMonth()->toDateString(),
                $nowDhaka->copy()->endOfMonth()->toDateString(),
            ]);
        }

        $q = trim($this->search);
        if ($q !== '') {
            $query->where(function (Builder $sub) use ($q): void {
                $sub->where('expense_head', 'like', '%'.$q.'%')
                    ->orWhere('notes', 'like', '%'.$q.'%')
                    ->orWhereHas('showroomManager', fn (Builder $u) => $u->where('name', 'like', '%'.$q.'%'));
            });
        }

        return $query;
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
