<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ChannelCollectionOverview extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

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
            Stat::make('Cash Collected', 'BDT '.number_format((float) $ch['cash'], 2))
                ->description($pct((float) $ch['cash']).' of total — Cash')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make('bKash Collected', 'BDT '.number_format((float) $ch['bkash'], 2))
                ->description($pct((float) $ch['bkash']).' of total — bKash')
                ->descriptionIcon('heroicon-m-device-phone-mobile')
                ->color('danger'),
            Stat::make('Nagad Collected', 'BDT '.number_format((float) $ch['nagad'], 2))
                ->description($pct((float) $ch['nagad']).' of total — Nagad')
                ->descriptionIcon('heroicon-m-device-phone-mobile')
                ->color('warning'),
            Stat::make('Bank Collected', 'BDT '.number_format((float) $ch['bank'], 2))
                ->description($pct((float) $ch['bank']).' of total — Bank')
                ->descriptionIcon('heroicon-m-building-library')
                ->color('info'),
        ];
    }
}
