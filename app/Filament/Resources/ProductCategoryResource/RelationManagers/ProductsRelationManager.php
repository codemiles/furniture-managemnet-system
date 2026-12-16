<?php

namespace App\Filament\Resources\ProductCategoryResource\RelationManagers;

use App\Filament\Resources\ProductCatalogResource;
use App\Models\ProductCatalog;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'products';

    protected static ?string $title = 'Models in this Category';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): Builder {
                if (! auth()->user()?->isAdminTier()) {
                    $query->where('is_active', true);
                }

                return $query;
            })
            ->columns([
                Tables\Columns\ImageColumn::make('thumbnail_url')
                    ->label('Image')
                    ->disk('public')
                    ->square(),
                Tables\Columns\TextColumn::make('model_code')
                    ->label('Code')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('model_name')
                    ->label('Model Name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('standard_price')
                    ->label('Price')
                    ->money('BDT')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier()),
            ])
            ->actions([
                Tables\Actions\Action::make('edit_model')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier())
                    ->url(fn (ProductCatalog $record): string => ProductCatalogResource::getUrl('edit', ['record' => $record])),
            ])
            ->bulkActions([]);
    }
}
