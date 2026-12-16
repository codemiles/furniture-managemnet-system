<?php

namespace App\Filament\Resources\ShowroomStockResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\ShowroomStockResource;
use App\Models\ProductCatalog;
use App\Services\InventoryService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListShowroomStocks extends ListRecords
{
    protected static string $resource = ShowroomStockResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('add_showroom_stock')
                ->label('Add Showroom Stock')
                ->color('primary')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => auth()->user()?->isRole(UserRole::ShowroomManager) === true)
                ->form([
                    Forms\Components\Select::make('product_id')
                        ->label('Furniture Model')
                        ->options(fn () => ProductCatalog::query()
                            ->where('is_active', true)
                            ->orderBy('model_name')
                            ->get()
                            ->mapWithKeys(fn (ProductCatalog $p) => [$p->id => "{$p->model_code} — {$p->model_name}"]))
                        ->searchable()
                        ->required(),
                    Forms\Components\TextInput::make('quantity')
                        ->label('Quantity to Add')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\TextInput::make('display_qty')
                        ->label('Display Units (Optional)')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->nullable(),
                    Forms\Components\Textarea::make('notes')
                        ->label('Notes (Optional)')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    $product = ProductCatalog::query()->findOrFail($data['product_id']);
                    app(InventoryService::class)->addShowroomStock(
                        auth()->user(),
                        $product,
                        (int) $data['quantity'],
                        isset($data['display_qty']) ? (int) $data['display_qty'] : null,
                        $data['notes'] ?? null
                    );

                    Notification::make()->title('Showroom stock replenished.')->success()->send();
                }),
        ];
    }
}
