<?php

namespace App\Filament\Widgets;

use App\Services\AnalyticsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ExecutiveKpiOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return auth()->user()?->isAdminTier() === true;
    }

    protected function getStats(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $kpis = app(AnalyticsService::class)->getKpis($preset, $from, $to);

        return [
            Stat::make('Total Order Value', 'BDT '.number_format((float) $kpis['total_order_value'], 2))
                ->description('কত টাকার অর্ডার হয়েছে (Approved, excl. cancelled)')
                ->descriptionIcon('heroicon-m-shopping-bag')
                ->color('primary'),
            Stat::make('Total Delivered Value', 'BDT '.number_format((float) $kpis['total_delivered_value'], 2))
                ->description('কত টাকার ডেলিভারি হয়েছে')
                ->descriptionIcon('heroicon-m-truck')
                ->color('success'),
            Stat::make('Total Money Collected', 'BDT '.number_format((float) $kpis['total_money_collected'], 2))
                ->description('মোট কত টাকা উঠেছে (Verified advance + due)')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make('Pending Collection on Delivery', 'BDT '.number_format((float) $kpis['pending_collection_on_delivery'], 2))
                ->description('ডেলিভারিতে কত টাকা পাবো')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning'),
            Stat::make('Recorded Expenses', 'BDT '.number_format((float) $kpis['recorded_expenses'], 2))
                ->description('Petty Cash + Servicing + Khata')
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('danger'),
        ];
    }
}
