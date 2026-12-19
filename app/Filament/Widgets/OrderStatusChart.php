<?php

namespace App\Filament\Widgets;

use App\Services\AnalyticsService;
use Filament\Widgets\ChartWidget;

class OrderStatusChart extends ChartWidget
{
    protected static ?string $heading = 'Orders by Status';

    protected static ?int $sort = 7;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    public static function canView(): bool
    {
        return auth()->user()?->isAdminTier() === true;
    }

    protected function getData(): array
    {
        $stats = app(AnalyticsService::class)->getStatusCounts();
        $labels = [];
        foreach ($stats['labels'] as $idx => $label) {
            $labels[] = "{$label} ({$stats['data'][$idx]})";
        }

        return [
            'datasets' => [
                [
                    'label' => 'Orders',
                    'data' => $stats['data'],
                    'backgroundColor' => [
                        '#f59e0b', '#ef4444', '#3b82f6', '#6366f1', '#8b5cf6',
                        '#ec4899', '#14b8a6', '#10b981', '#78716c', '#f97316',
                    ],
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
            'cutout' => '66%',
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
                        'padding' => 12,
                        'font' => ['size' => 11],
                    ],
                ],
            ],
        ];
    }
}
