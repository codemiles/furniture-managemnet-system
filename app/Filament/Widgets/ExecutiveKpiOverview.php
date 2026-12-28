<?php

namespace App\Filament\Widgets;

use App\Services\AnalyticsService;
use App\Support\ErpMoney;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ExecutiveKpiOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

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
        $rangeLabel = $kpis['range']['from_dhaka'].' to '.$kpis['range']['to_dhaka'];
        $cancelledHeld = (string) ($kpis['cancelled_advance_held'] ?? '0.00');
        $collectedDesc = 'Verified payments (active orders)';
        if (bccomp($cancelledHeld, '0.00', 2) > 0) {
            $collectedDesc .= ' · Advance held on cancelled: '.ErpMoney::format($cancelledHeld);
        }

        return [
            Stat::make('Total Order Value', ErpMoney::format($kpis['total_order_value']))
                ->description("Active orders ({$rangeLabel})")
                ->icon('heroicon-o-shopping-bag')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Total Delivered Value', ErpMoney::format($kpis['total_delivered_value']))
                ->description("Delivered active orders ({$rangeLabel})")
                ->icon('heroicon-o-truck')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Total Money Collected', ErpMoney::format($kpis['total_money_collected']))
                ->description($collectedDesc)
                ->icon('heroicon-o-banknotes')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Pending Collection on Delivery', ErpMoney::format($kpis['pending_collection_on_delivery']))
                ->description('Order Total − Collected')
                ->icon('heroicon-o-clock')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Recorded Expenses', ErpMoney::format($kpis['recorded_expenses']))
                ->description('Petty Cash + Servicing + Khata')
                ->icon('heroicon-o-receipt-percent')
                ->extraAttributes(['data-kpi-tone' => 'rose']),
        ];
    }
}
