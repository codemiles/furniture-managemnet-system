<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SalesSummaryOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return auth()->user()?->isRole(UserRole::SalesManager) === true;
    }

    protected function getStats(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $kpis = app(AnalyticsService::class)->getKpis($preset, $from, $to);

        return [
            Stat::make('Total Order Value', 'BDT '.number_format((float) $kpis['total_order_value'], 2))
                ->description('Approved orders in period')
                ->descriptionIcon('heroicon-m-shopping-bag')
                ->color('primary'),
            Stat::make('Total Money Collected', 'BDT '.number_format((float) $kpis['total_money_collected'], 2))
                ->description('Verified advance & due payments')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make('Pending Collection on Delivery', 'BDT '.number_format((float) $kpis['pending_collection_on_delivery'], 2))
                ->description('Approved, undelivered orders')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning'),
        ];
    }
}
