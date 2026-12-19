<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use App\Support\ErpMoney;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SalesSummaryOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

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
            Stat::make('Total Order Value', ErpMoney::format($kpis['total_order_value']))
                ->description('Approved product sales (excl. delivery charge)')
                ->icon('heroicon-o-shopping-bag')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Total Money Collected', ErpMoney::format($kpis['total_money_collected']))
                ->description('Verified advance & due payments')
                ->icon('heroicon-o-banknotes')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Pending Collection on Delivery', ErpMoney::format($kpis['pending_collection_on_delivery']))
                ->description('Approved, undelivered orders')
                ->icon('heroicon-o-clock')
                ->extraAttributes(['data-kpi-tone' => 'blue']),
        ];
    }
}
