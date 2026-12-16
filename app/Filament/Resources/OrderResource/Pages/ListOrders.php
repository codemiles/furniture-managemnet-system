<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        if (auth()->user()?->isRole(UserRole::FactoryManager)) {
            return [
                'all' => Tab::make('All Factory Jobs'),
                'new_jobs' => Tab::make('New Orders')
                    ->modifyQueryUsing(fn (Builder $query) => $query
                        ->where('internal_status', OrderStatus::OrderApproved->value)
                        ->whereNull('factory_understood_at')),
                'understood' => Tab::make('Understood (Not Started)')
                    ->modifyQueryUsing(fn (Builder $query) => $query
                        ->where('internal_status', OrderStatus::OrderApproved->value)
                        ->whereNotNull('factory_understood_at')),
                'in_production' => Tab::make('In Production')
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('internal_status', OrderStatus::InProduction->value)),
                'done' => Tab::make('Production Done')
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('internal_status', OrderStatus::ProductionDone->value)),
                'stop_work' => Tab::make('Stop-Work / Updates')
                    ->modifyQueryUsing(fn (Builder $query) => $query->where(function (Builder $q): void {
                        $q->where(function (Builder $c): void {
                            $c->where('internal_status', OrderStatus::Cancelled->value)
                                ->whereNull('stop_work_acknowledged_at');
                        })->orWhereHas('changeRequests', fn (Builder $cr) => $cr->whereNull('factory_acknowledged_at'));
                    })),
            ];
        }

        return [
            'all' => Tab::make('All Orders'),
            'pending' => Tab::make('Pending Approval')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('internal_status', OrderStatus::PendingApproval->value)),
            'correction' => Tab::make('Correction Needed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('internal_status', OrderStatus::CorrectionNeeded->value)),
            'approved' => Tab::make('Approved & Active')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('internal_status', [
                    OrderStatus::OrderApproved->value,
                    OrderStatus::InProduction->value,
                    OrderStatus::ProductionDone->value,
                    OrderStatus::PolishRunning->value,
                    OrderStatus::ReadyToDelivery->value,
                ])),
            'delivered' => Tab::make('Delivered')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('internal_status', OrderStatus::Delivered->value)),
        ];
    }
}
