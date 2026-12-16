<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class SalespersonPerformanceChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Salesperson Performance (BDT)';

    protected static ?int $sort = 7;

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

        $rows = app(AnalyticsService::class)->getSalespersonPerformance($preset, $from, $to);

        return [
            'datasets' => [
                [
                    'label' => 'Approved Order Value (BDT)',
                    'data' => array_map(fn ($r) => (float) $r['order_value'], $rows),
                    'backgroundColor' => '#0f766e',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 8,
                    'borderSkipped' => false,
                    'maxBarThickness' => 44,
                ],
                [
                    'label' => 'Verified Advance (BDT)',
                    'data' => array_map(fn ($r) => (float) $r['verified_advance'], $rows),
                    'backgroundColor' => '#6366f1',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 8,
                    'borderSkipped' => false,
                    'maxBarThickness' => 44,
                ],
            ],
            'labels' => array_map(fn ($r) => "{$r['name']} ({$r['order_count']} orders)", $rows),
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
