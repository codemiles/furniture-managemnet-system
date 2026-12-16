<?php

namespace App\Filament\Widgets;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\RawMaterial;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FactorySummaryOverview extends BaseWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) === true;
    }

    protected function getStats(): array
    {
        $newJobs = Order::query()
            ->where('fulfillment_source', FulfillmentSource::Factory->value)
            ->where('internal_status', OrderStatus::OrderApproved->value)
            ->count();

        $inProduction = Order::query()
            ->where('fulfillment_source', FulfillmentSource::Factory->value)
            ->where('internal_status', OrderStatus::InProduction->value)
            ->count();

        $lowStock = RawMaterial::query()
            ->whereColumn('current_stock', '<=', 'low_stock_threshold')
            ->count();

        return [
            Stat::make('New Job Sheets', (string) $newJobs)
                ->description('Approved orders waiting to start')
                ->descriptionIcon('heroicon-m-clipboard-document-list')
                ->color('info'),
            Stat::make('In Production', (string) $inProduction)
                ->description('Currently being built')
                ->descriptionIcon('heroicon-m-wrench-screwdriver')
                ->color('primary'),
            Stat::make('Low Stock Materials', (string) $lowStock)
                ->description('Raw materials at/below threshold')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($lowStock > 0 ? 'danger' : 'success'),
        ];
    }
}
