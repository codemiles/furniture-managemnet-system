<?php

namespace App\Filament\Resources;

use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Filament\Resources\RawMaterialResource\Pages;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Services\InventoryService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use InvalidArgumentException;

class RawMaterialResource extends Resource
{
    protected static ?string $model = RawMaterial::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Raw Material Store';

    protected static ?string $navigationGroup = 'Inventory & Factory Ops';

    protected static ?int $navigationSort = 40;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Raw Material Specification (Quantity Only — No Supplier Cost)')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Material Name')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('e.g. Chittagong Teak Wood, 2-Inch Perak'),
                        Forms\Components\Select::make('category')
                            ->options([
                                'Wood / Kath' => 'Wood / Kath',
                                'Board' => 'Board',
                                'Hardware / Perak-Hinge' => 'Hardware / Perak-Hinge',
                                'Varnish / Paint' => 'Varnish / Paint',
                                'Foam / Fabric' => 'Foam / Fabric',
                                'Others' => 'Others',
                            ])
                            ->searchable()
                            ->required(),
                        Forms\Components\Select::make('unit')
                            ->options([
                                'CFT' => 'CFT',
                                'Sq. Ft.' => 'Sq. Ft.',
                                'KG' => 'KG',
                                'Piece' => 'Piece',
                                'Liter' => 'Liter',
                            ])
                            ->required(),
                        Forms\Components\TextInput::make('low_stock_threshold')
                            ->label('Low Stock Alert Threshold')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->required(),
                        Forms\Components\TextInput::make('current_stock')
                            ->label('Opening Stock (Optional)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->visibleOn('create'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('name')->searchable()->sortable()->weight('bold'),
                        Tables\Columns\TextColumn::make('category')->badge()->sortable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('current_stock')
                            ->label('Current Stock')
                            ->formatStateUsing(fn (RawMaterial $record): string => 'Stock: '.number_format((float) $record->current_stock, 2).' '.$record->unit)
                            ->weight('semibold')
                            ->sortable(),
                        Tables\Columns\TextColumn::make('low_stock_threshold')
                            ->label('Threshold')
                            ->formatStateUsing(fn (RawMaterial $record): string => 'Min: '.number_format((float) $record->low_stock_threshold, 2).' '.$record->unit)
                            ->size('xs')
                            ->color('gray'),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('stock_alert')
                        ->label('Stock Status')
                        ->state(fn (RawMaterial $record): string => bccomp((string) $record->current_stock, (string) $record->low_stock_threshold, 2) <= 0 ? 'Low Stock' : 'OK')
                        ->badge()
                        ->color(fn (string $state): string => $state === 'Low Stock' ? 'danger' : 'success'),
                ])->from('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')
                    ->options([
                        'Wood / Kath' => 'Wood / Kath',
                        'Board' => 'Board',
                        'Hardware / Perak-Hinge' => 'Hardware / Perak-Hinge',
                        'Varnish / Paint' => 'Varnish / Paint',
                        'Foam / Fabric' => 'Foam / Fabric',
                        'Others' => 'Others',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('stock_in')
                    ->label('Stock In')
                    ->button()
                    ->size('sm')
                    ->color('success')
                    ->icon('heroicon-o-plus-circle')
                    ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true)
                    ->form(fn (RawMaterial $record): array => [
                        Forms\Components\TextInput::make('quantity')
                            ->label("Quantity Received ({$record->unit})")
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01')
                            ->required(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Note (Optional — no supplier cost)')
                            ->rows(2),
                    ])
                    ->action(function (RawMaterial $record, array $data): void {
                        app(InventoryService::class)->rawMaterialStockIn(
                            auth()->user(),
                            $record,
                            $data['quantity'],
                            $data['notes'] ?? null
                        );

                        Notification::make()->title('Stock added.')->success()->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('store_out')
                        ->label('Store Out')
                        ->color('warning')
                        ->icon('heroicon-o-minus-circle')
                        ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true)
                        ->form(fn (RawMaterial $record): array => [
                            Forms\Components\Placeholder::make('available')
                                ->label('Available Stock')
                                ->content("{$record->current_stock} {$record->unit}"),
                            Forms\Components\TextInput::make('quantity')
                                ->label("Quantity Issued ({$record->unit})")
                                ->numeric()
                                ->minValue(0.01)
                                ->step('0.01')
                                ->required(),
                            Forms\Components\Select::make('order_id')
                                ->label('Order (Optional)')
                                ->options(fn () => Order::query()
                                    ->where('fulfillment_source', FulfillmentSource::Factory->value)
                                    ->whereNotNull('approved_at')
                                    ->orderByDesc('id')
                                    ->limit(50)
                                    ->pluck('invoice_no', 'id'))
                                ->searchable()
                                ->nullable(),
                            Forms\Components\Textarea::make('notes')->label('Note (Optional)')->rows(2),
                        ])
                        ->action(function (RawMaterial $record, array $data): void {
                            try {
                                app(InventoryService::class)->rawMaterialProductionOut(
                                    auth()->user(),
                                    $record,
                                    $data['quantity'],
                                    $data['order_id'] ? (int) $data['order_id'] : null,
                                    $data['notes'] ?? null
                                );

                                Notification::make()->title('Material issued from store.')->success()->send();
                            } catch (InvalidArgumentException $e) {
                                Notification::make()->title('Stock Guard Blocked')->body($e->getMessage())->danger()->send();
                            }
                        }),

                    Tables\Actions\Action::make('return_in')
                        ->label('Return')
                        ->color('info')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true)
                        ->form(fn (RawMaterial $record): array => [
                            Forms\Components\TextInput::make('quantity')
                                ->label("Quantity Returned ({$record->unit})")
                                ->numeric()
                                ->minValue(0.01)
                                ->step('0.01')
                                ->required(),
                            Forms\Components\Select::make('order_id')
                                ->label('Order (Optional, e.g. Cancelled Job)')
                                ->options(fn () => Order::query()
                                    ->where('fulfillment_source', FulfillmentSource::Factory->value)
                                    ->whereNotNull('approved_at')
                                    ->orderByDesc('id')
                                    ->limit(50)
                                    ->pluck('invoice_no', 'id'))
                                ->searchable()
                                ->nullable(),
                            Forms\Components\Textarea::make('notes')->label('Return Note (Optional)')->rows(2),
                        ])
                        ->action(function (RawMaterial $record, array $data): void {
                            app(InventoryService::class)->rawMaterialReturnIn(
                                auth()->user(),
                                $record,
                                $data['quantity'],
                                $data['order_id'] ? (int) $data['order_id'] : null,
                                $data['notes'] ?? null
                            );

                            Notification::make()->title('Returned material added back to store.')->success()->send();
                        }),

                    Tables\Actions\EditAction::make(),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRawMaterials::route('/'),
            'create' => Pages\CreateRawMaterial::route('/create'),
            'edit' => Pages\EditRawMaterial::route('/{record}/edit'),
        ];
    }
}
