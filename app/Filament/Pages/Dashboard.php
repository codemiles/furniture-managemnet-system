<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Support\ErpDate;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function filtersForm(Form $form): Form
    {
        $showFilter = in_array(auth()->user()?->role, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::ShowroomManager,
            UserRole::SalesManager,
        ], true);

        if (! $showFilter) {
            return $form->schema([]);
        }

        return $form
            ->schema([
                Section::make('Date Filter (Asia/Dhaka)')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Select::make('preset')
                            ->label('Period')
                            ->options([
                                'today' => 'Today',
                                'this_week' => 'This Week',
                                'this_month' => 'This Month',
                                'custom' => 'Custom Range',
                                'all_time' => 'All Time',
                            ])
                            ->default('this_month')
                            ->live(),
                        DatePicker::make('startDate')
                            ->label('From (Dhaka)')
                            ->default(ErpDate::nowDhaka()->startOfMonth()->toDateString())
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection(),
                        DatePicker::make('endDate')
                            ->label('To (Dhaka)')
                            ->default(ErpDate::nowDhaka()->toDateString())
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection(),
                    ]),
            ]);
    }
}
