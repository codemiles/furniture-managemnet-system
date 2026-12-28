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

        $kpis = app(AnalyticsService::class)->getKpis($preset, $from, $to, auth()->id());
        $rangeLabel = $kpis['range']['from_dhaka'].' to '.$kpis['range']['to_dhaka'];

        return [
            Stat::make('Total Order Value', ErpMoney::format($kpis['total_order_value']))
                ->description("Your own orders · {$rangeLabel}")
                ->icon('heroicon-o-shopping-bag')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Total Money Collected', ErpMoney::format($kpis['total_money_collected']))
                ->description('Verified payments (your active orders)')
                ->icon('heroicon-o-banknotes')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Pending Collection on Delivery', ErpMoney::format($kpis['pending_collection_on_delivery']))
                ->description('Order Total − Collected')
                ->icon('heroicon-o-clock')
                ->extraAttributes(['data-kpi-tone' => 'blue']),
        ];
    }
}
