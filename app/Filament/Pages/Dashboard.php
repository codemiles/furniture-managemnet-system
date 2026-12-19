<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Support\ErpDate;
use Filament\Forms\Form;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $view = 'filament.pages.dashboard';

    public string $customStartDate = '';

    public string $customEndDate = '';

    public function mount(): void
    {
        $nowDhaka = ErpDate::nowDhaka();
        $defaultStart = $nowDhaka->copy()->startOfMonth()->toDateString();
        $defaultEnd = $nowDhaka->toDateString();

        $this->filters = array_merge([
            'preset' => 'this_month',
            'startDate' => $defaultStart,
            'endDate' => $defaultEnd,
        ], is_array($this->filters) ? $this->filters : []);

        $this->customStartDate = (string) ($this->filters['startDate'] ?? $defaultStart);
        $this->customEndDate = (string) ($this->filters['endDate'] ?? $defaultEnd);
    }

    public function filtersForm(Form $form): Form
    {
        // Replaced by compact segmented chips in the custom dashboard view.
        return $form->schema([]);
    }

    public function showsDateFilter(): bool
    {
        return in_array(auth()->user()?->role, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::ShowroomManager,
            UserRole::SalesManager,
        ], true);
    }

    public function setDatePreset(string $preset): void
    {
        $allowed = ['today', 'this_week', 'this_month', 'custom'];
        if (! in_array($preset, $allowed, true)) {
            $preset = 'this_month';
        }

        $this->filters['preset'] = $preset;
        $this->dispatch('$refresh');
    }

    public function applyCustomDateRange(): void
    {
        $nowDhaka = ErpDate::nowDhaka();
        $start = trim($this->customStartDate) !== '' ? $this->customStartDate : $nowDhaka->copy()->startOfMonth()->toDateString();
        $end = trim($this->customEndDate) !== '' ? $this->customEndDate : $nowDhaka->toDateString();

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        $this->customStartDate = $start;
        $this->customEndDate = $end;

        $this->filters['preset'] = 'custom';
        $this->filters['startDate'] = $start;
        $this->filters['endDate'] = $end;

        $this->dispatch('$refresh');
    }
}
