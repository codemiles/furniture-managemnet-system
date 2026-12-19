<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use App\Support\ErpMoney;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class ChannelCollectionChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Collection by Channel (Amount & %)';

    protected static ?int $sort = 6;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    public static function canView(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::ShowroomManager], true);
    }

    protected function getData(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $kpis = app(AnalyticsService::class)->getKpis($preset, $from, $to);
        $ch = $kpis['channels'];
        $total = max(0.01, (float) $kpis['total_money_collected']);

        $labels = [];
        $values = [];
        foreach (['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'bank' => 'Bank'] as $key => $title) {
            $amt = (float) ($ch[$key] ?? 0);
            $pct = ((float) $kpis['total_money_collected'] > 0) ? round(($amt / $total) * 100, 1) : 0;
            $labels[] = "{$title}: ".ErpMoney::format($amt)." ({$pct}%)";
            $values[] = $amt;
        }

        return [
            'datasets' => [
                [
                    'label' => 'BDT Collected',
                    'data' => $values,
                    'backgroundColor' => ['#059669', '#db2777', '#ea580c', '#2563eb'],
                    'borderColor' => '#ffffff',
                    'borderWidth' => 3,
                    'hoverOffset' => 8,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getOptions(): array
    {
        return [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'cutout' => '68%',
            'scales' => [
                'x' => ['display' => false],
                'y' => ['display' => false],
            ],
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                    'labels' => [
                        'usePointStyle' => true,
                        'pointStyle' => 'circle',
                        'boxWidth' => 8,
                        'padding' => 14,
                        'font' => ['size' => 11],
                    ],
                ],
            ],
        ];
    }
}
