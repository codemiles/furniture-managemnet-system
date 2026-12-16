<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Support\ErpDate;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Page;

class Reports extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-document-arrow-down';

    protected static ?string $navigationLabel = 'Reports (PDF & Excel)';

    protected static ?string $navigationGroup = 'Executive & Reports';

    protected static ?int $navigationSort = 51;

    protected static string $view = 'filament.pages.reports';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::SalesManager], true);
    }

    public function mount(): void
    {
        $isAdmin = auth()->user()?->isAdminTier() === true;

        $this->form->fill([
            'type' => $isAdmin ? 'financial_summary' : 'model_wise_sales',
            'preset' => 'this_month',
            'start_date' => ErpDate::nowDhaka()->startOfMonth()->toDateString(),
            'end_date' => ErpDate::nowDhaka()->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        $isAdmin = auth()->user()?->isAdminTier() === true;

        $options = $isAdmin
            ? [
                'financial_summary' => 'Financial Summary',
                'orders' => 'Orders Report',
                'channel_collection' => 'Channel Collection (Cash/bKash/Nagad/Bank)',
                'expenses' => 'Recorded Expenses (Petty Cash + Servicing + Khata)',
                'overdue' => 'Overdue Orders',
                'stock' => 'Raw Material & Showroom Stock',
                'model_wise_sales' => 'Model-Wise Sales Report',
            ]
            : [
                'model_wise_sales' => 'Model-Wise Sales Report',
            ];

        return $form
            ->schema([
                Section::make('Export Reports (Asia/Dhaka)')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('type')
                            ->label('Report Type')
                            ->options($options)
                            ->required(),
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
                            ->live()
                            ->required(),
                        DatePicker::make('start_date')
                            ->label('From Date (Dhaka)')
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection(),
                        DatePicker::make('end_date')
                            ->label('To Date (Dhaka)')
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection(),
                    ]),
            ])
            ->statePath('data');
    }

    public function exportPdf(): void
    {
        $this->redirect($this->buildExportUrl('pdf'));
    }

    public function exportCsv(): void
    {
        $this->redirect($this->buildExportUrl('csv'));
    }

    private function buildExportUrl(string $format): string
    {
        $state = $this->form->getState();

        return route('erp.reports.export', [
            'type' => $state['type'],
            'format' => $format,
            'preset' => $state['preset'],
            'start_date' => $state['start_date'] ?? null,
            'end_date' => $state['end_date'] ?? null,
        ]);
    }
}
