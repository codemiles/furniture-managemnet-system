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

        return [
            Stat::make('Total Order Value', ErpMoney::format($kpis['total_order_value']))
                ->description('কত টাকার সেল হয়েছে (Excl. delivery charge & cancelled)')
                ->icon('heroicon-o-shopping-bag')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Total Delivered Value', ErpMoney::format($kpis['total_delivered_value']))
                ->description('কত টাকার ডেলিভারি হয়েছে (Excl. delivery charge)')
                ->icon('heroicon-o-truck')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Total Money Collected', ErpMoney::format($kpis['total_money_collected']))
                ->description('মোট কত টাকা উঠেছে (Verified advance + due)')
                ->icon('heroicon-o-banknotes')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('Pending Collection on Delivery', ErpMoney::format($kpis['pending_collection_on_delivery']))
                ->description('ডেলিভারিতে কত টাকা পাবো')
                ->icon('heroicon-o-clock')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Recorded Expenses', ErpMoney::format($kpis['recorded_expenses']))
                ->description('Petty Cash + Servicing + Khata')
                ->icon('heroicon-o-receipt-percent')
                ->extraAttributes(['data-kpi-tone' => 'rose']),
        ];
    }
}
