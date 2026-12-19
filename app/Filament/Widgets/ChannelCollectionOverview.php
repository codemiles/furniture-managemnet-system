<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use App\Support\ErpMoney;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ChannelCollectionOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::ShowroomManager], true);
    }

    protected function getStats(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $kpis = app(AnalyticsService::class)->getKpis($preset, $from, $to);
        $ch = $kpis['channels'];
        $total = (float) $kpis['total_money_collected'];
        $pct = static fn (float $amt): string => $total > 0 ? round(($amt / $total) * 100, 1).'%' : '0%';

        return [
            Stat::make('Cash Collected', ErpMoney::format($ch['cash']))
                ->description($pct((float) $ch['cash']).' of total — Cash')
                ->icon('heroicon-o-banknotes')
                ->extraAttributes(['data-kpi-tone' => 'emerald']),
            Stat::make('bKash Collected', ErpMoney::format($ch['bkash']))
                ->description($pct((float) $ch['bkash']).' of total — bKash')
                ->icon('heroicon-o-device-phone-mobile')
                ->extraAttributes(['data-kpi-tone' => 'rose']),
            Stat::make('Nagad Collected', ErpMoney::format($ch['nagad']))
                ->description($pct((float) $ch['nagad']).' of total — Nagad')
                ->icon('heroicon-o-device-phone-mobile')
                ->extraAttributes(['data-kpi-tone' => 'amber']),
            Stat::make('Bank Collected', ErpMoney::format($ch['bank']))
                ->description($pct((float) $ch['bank']).' of total — Bank')
                ->icon('heroicon-o-building-library')
                ->extraAttributes(['data-kpi-tone' => 'blue']),
        ];
    }
}
