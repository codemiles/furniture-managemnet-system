<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductCategoryResource\Pages;
use App\Filament\Resources\ProductCategoryResource\RelationManagers\ProductsRelationManager;
use App\Models\ProductCategory;
use App\Services\ActivityLogger;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductCategoryResource extends Resource
{
    protected static ?string $model = ProductCategory::class;

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Model Categories';

    protected static ?string $navigationGroup = 'Catalog & Customers';

    protected static ?int $navigationSort = 19;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (auth()->user()?->isAdminTier()) {
            $query->withCount('products as products_count');
        } else {
            $query->where('is_active', true)
                ->withCount('activeProducts as products_count');
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Model Category')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Category Name')
                            ->required()
                            ->maxLength(100)
                            ->unique(ignoreRecord: true)
                            ->placeholder('e.g. Dining Set, Sofa, Wardrobe'),
                        Forms\Components\Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\TextColumn::make('name')
                        ->label('Category Name')
                        ->searchable()
                        ->sortable()
                        ->weight('bold'),
                    Tables\Columns\TextColumn::make('products_count')
                        ->label('Total Models')
                        ->badge()
                        ->color(fn (int $state): string => $state > 0 ? 'primary' : 'gray')
                        ->formatStateUsing(fn (int $state): string => $state.($state === 1 ? ' model' : ' models'))
                        ->sortable()
                        ->grow(false),
                ])->from('md'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->button()->size('sm'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\Action::make('toggle_active')
                        ->label(fn (ProductCategory $record): string => $record->is_active ? 'Archive' : 'Activate')
                        ->color(fn (ProductCategory $record): string => $record->is_active ? 'warning' : 'success')
                        ->requiresConfirmation()
                        ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier())
                        ->action(function (ProductCategory $record): void {
                            $record->update(['is_active' => ! $record->is_active]);

                            app(ActivityLogger::class)->log(
                                'CATEGORY_STATUS_CHANGED',
                                "Set category [{$record->name}] active status to ".($record->is_active ? 'active' : 'archived').'.',
                                auth()->user(),
                                'product_category',
                                $record->id
                            );
                        }),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Category Summary')
                    ->columns(['default' => 2, 'md' => 3])
                    ->schema([
                        Infolists\Components\TextEntry::make('name')
                            ->label('Category Name')
                            ->weight('bold'),
                        Infolists\Components\TextEntry::make('products_count')
                            ->label('Total Models')
                            ->badge()
                            ->color('primary'),
                        Infolists\Components\IconEntry::make('is_active')
                            ->label('Active')
                            ->boolean(),
                    ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ProductsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductCategories::route('/'),
            'create' => Pages\CreateProductCategory::route('/create'),
            'view' => Pages\ViewProductCategory::route('/{record}'),
            'edit' => Pages\EditProductCategory::route('/{record}/edit'),
        ];
    }
}
