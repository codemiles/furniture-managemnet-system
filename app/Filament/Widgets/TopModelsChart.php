<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Services\AnalyticsService;
use App\Support\ErpMoney;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class TopModelsChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static string $view = 'filament.widgets.top-models-chart';

    protected static ?string $heading = 'Top Ordered Models (BDT & Units)';

    protected static ?int $sort = 4;

    protected static ?string $maxHeight = '260px';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    public static function canView(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::SalesManager], true);
    }

    /**
     * @return array<int, array{model_code: string, model_name: string, units: int, bdt: float, formatted_bdt: string}>
     */
    public function getRankedModels(): array
    {
        $preset = (string) ($this->filters['preset'] ?? 'this_month');
        $from = $this->filters['startDate'] ?? null;
        $to = $this->filters['endDate'] ?? null;

        $user = auth()->user();
        $salesManagerId = $user?->isRole(UserRole::SalesManager) ? $user->id : null;

        $rows = app(AnalyticsService::class)->getTopModels($preset, $from, $to, 7, $salesManagerId);

        return array_map(static fn (array $r): array => [
            'model_code' => (string) ($r['model_code'] ?? ''),
            'model_name' => (string) ($r['model_name'] ?? $r['model_code'] ?? ''),
            'units' => (int) ($r['units'] ?? 0),
            'bdt' => (float) ($r['bdt'] ?? 0),
            'formatted_bdt' => ErpMoney::format($r['bdt'] ?? 0),
        ], $rows);
    }

    protected function getData(): array
    {
        $rows = $this->getRankedModels();

        return [
            'datasets' => [
                [
                    'label' => 'Order Value (৳)',
                    'data' => array_map(fn ($r) => (float) $r['bdt'], $rows),
                    'backgroundColor' => '#b45309',
                    'borderColor' => 'transparent',
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'borderSkipped' => false,
                    'maxBarThickness' => 22,
                ],
            ],
            'labels' => array_map(fn ($r) => "{$r['model_code']} ({$r['units']} pcs)", $rows),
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
