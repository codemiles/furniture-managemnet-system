<?php

namespace App\Filament\Widgets;

use App\Services\AnalyticsService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class OrderComparisonChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Order Value vs Delivered vs Collection (BDT)';

    protected static ?int $sort = 5;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    public static function canView(): bool
    {
        return auth()->user()?->isAdminTier() === true;
    }

    protected function getData(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $series = app(AnalyticsService::class)->getComparisonSeries($preset, $from, $to);

        return [
            'datasets' => [
                [
                    'label' => 'Order Value',
                    'data' => $series['order'],
                    'backgroundColor' => '#d97706',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'borderSkipped' => false,
                    'maxBarThickness' => 20,
                ],
                [
                    'label' => 'Delivered Value',
                    'data' => $series['delivered'],
                    'backgroundColor' => '#059669',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'borderSkipped' => false,
                    'maxBarThickness' => 20,
                ],
                [
                    'label' => 'Collected',
                    'data' => $series['collected'],
                    'backgroundColor' => '#2563eb',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'borderSkipped' => false,
                    'maxBarThickness' => 20,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'scales' => [
                'x' => [
                    'grid' => ['display' => false],
                ],
                'y' => [
                    'beginAtZero' => true,
                    'border' => ['display' => false],
                    'grid' => ['color' => 'rgba(120, 113, 108, 0.12)'],
                ],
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
