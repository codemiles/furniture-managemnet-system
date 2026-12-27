<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FactoryReadyStockResource\Pages;
use App\Models\FactoryReadyStock;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FactoryReadyStockResource extends Resource
{
    protected static ?string $model = FactoryReadyStock::class;

    protected static ?string $navigationIcon = 'heroicon-o-archive-box';

    protected static ?string $navigationLabel = 'Factory Ready Stock';

    protected static ?string $modelLabel = 'Factory Ready Stock';

    protected static ?string $pluralModelLabel = 'Factory Ready Stock';

    protected static ?string $navigationGroup = 'Factory Operations';

    protected static ?int $navigationSort = 31;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['product', 'updatedBy']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([])->actions([])->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFactoryReadyStocks::route('/'),
        ];
    }
}
