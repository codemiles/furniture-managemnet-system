<?php

namespace App\Filament\Resources\ErpNotificationResource\Pages;

use App\Filament\Resources\ErpNotificationResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ListErpNotifications extends ListRecords
{
    protected static string $resource = ErpNotificationResource::class;

    #[On('erp-refresh-notifications')]
    public function refreshLiveNotifications(): void
    {
        // Re-renders the table & unread tab badge smoothly when live polling detects a new alert
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('mark_all_read')
                ->label('Mark All as Read')
                ->action(function (): void {
                    ErpNotificationResource::getEloquentQuery()
                        ->where('is_read', false)
                        ->update(['is_read' => true, 'read_at' => now()]);
                }),
        ];
    }

    public function getTabs(): array
    {
        $unreadCount = ErpNotificationResource::getEloquentQuery()
            ->where('is_read', false)
            ->count();

        return [
            'all' => Tab::make('All'),
            'unread' => Tab::make('Unread')
                ->badge($unreadCount > 0 ? $unreadCount : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_read', false)),
            'read' => Tab::make('Read')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_read', true)),
        ];
    }

    protected function paginateTableQuery(Builder $query): Paginator
    {
        return $query->simplePaginate(
            $this->getTableRecordsPerPage() === 'all' ? $query->toBase()->getCountForPagination() : $this->getTableRecordsPerPage()
        );
    }
}
