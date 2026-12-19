<?php

namespace App\Filament\Resources;

use App\Enums\UserRole;
use App\Filament\Resources\ShowroomStockResource\Pages;
use App\Models\ShowroomStock;
use App\Services\InventoryService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ShowroomStockResource extends Resource
{
    protected static ?string $model = ShowroomStock::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Showroom Ready Stock';

    protected static ?string $navigationGroup = 'Showroom Operations';

    protected static ?int $navigationSort = 41;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('product');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('product.model_code')
                            ->label('Model Code')
                            ->searchable()
                            ->sortable()
                            ->weight('bold'),
                        Tables\Columns\TextColumn::make('product.model_name')
                            ->label('Model Name')
                            ->size('sm')
                            ->color('gray')
                            ->searchable()
                            ->sortable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('available_qty')
                            ->label('Available Qty')
                            ->badge()
                            ->formatStateUsing(fn (int $state): string => "Avail: {$state}")
                            ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                            ->sortable(),
                        Tables\Columns\TextColumn::make('display_qty')
                            ->label('Display Qty')
                            ->formatStateUsing(fn (int $state): string => "Display: {$state}")
                            ->size('xs')
                            ->color('gray')
                            ->sortable(),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('product.category')
                        ->label('Category')
                        ->badge()
                        ->visibleFrom('md'),
                ])->from('md'),
            ])
            ->actions([
                Tables\Actions\Action::make('replenish')
                    ->label('Add Stock')
                    ->button()
                    ->size('sm')
                    ->color('success')
                    ->icon('heroicon-o-plus-circle')
                    ->visible(fn (): bool => auth()->user()?->isRole(UserRole::ShowroomManager) === true)
                    ->form(fn (ShowroomStock $record): array => [
                        Forms\Components\TextInput::make('quantity')
                            ->label('Units to Add')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        Forms\Components\TextInput::make('display_qty')
                            ->label('Display Qty (Optional)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default($record->display_qty),
                        Forms\Components\Textarea::make('notes')->label('Note (Optional)')->rows(2),
                    ])
                    ->action(function (ShowroomStock $record, array $data): void {
                        app(InventoryService::class)->addShowroomStock(
                            auth()->user(),
                            $record->product,
                            (int) $data['quantity'],
                            isset($data['display_qty']) ? (int) $data['display_qty'] : null,
                            $data['notes'] ?? null
                        );

                        Notification::make()->title('Showroom stock updated.')->success()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShowroomStocks::route('/'),
        ];
    }
}
