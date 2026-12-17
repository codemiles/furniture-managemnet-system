<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductCatalogResource\Pages;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Services\ActivityLogger;
use App\Services\CatalogCacheService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ProductCatalogResource extends Resource
{
    protected static ?string $model = ProductCatalog::class;

    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'Product Catalog';

    protected static ?string $navigationGroup = 'Catalog & Customers';

    protected static ?int $navigationSort = 20;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (! auth()->user()?->isAdminTier()) {
            $query->where('is_active', true);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Furniture Model Details')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('model_code')
                            ->label('Model Code')
                            ->required()
                            ->maxLength(64)
                            ->unique(ignoreRecord: true)
                            ->placeholder('e.g. SOFA-101'),
                        Forms\Components\TextInput::make('model_name')
                            ->label('Model Name')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('e.g. Royal 3-Seater Sofa'),
                        Forms\Components\Select::make('category')
                            ->label('Model Category')
                            ->options(fn () => CatalogCacheService::activeCategoryOptions())
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')
                                    ->label('New Category Name')
                                    ->required()
                                    ->maxLength(100)
                                    ->unique('product_categories', 'name'),
                            ])
                            ->createOptionUsing(function (array $data): string {
                                Gate::authorize('create', ProductCategory::class);

                                $cat = ProductCategory::query()->create([
                                    'name' => trim((string) $data['name']),
                                    'is_active' => true,
                                ]);

                                app(ActivityLogger::class)->log(
                                    'CATEGORY_CREATED',
                                    "Created model category [{$cat->name}].",
                                    auth()->user(),
                                    'product_category',
                                    $cat->id
                                );

                                return $cat->name;
                            })
                            ->searchable()
                            ->required(),
                        Forms\Components\TextInput::make('standard_price')
                            ->label('Standard Price (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->prefix('BDT')
                            ->required(),
                        Forms\Components\FileUpload::make('thumbnail_url')
                            ->label('Model Image')
                            ->image()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->disk('public')
                            ->directory('catalog-thumbnails')
                            ->maxSize(15360)
                            ->imageResizeMode('contain')
                            ->imageResizeTargetWidth('1200')
                            ->columnSpanFull(),
                        Forms\Components\Toggle::make('is_active')
                            ->label('Active in Catalog')
                            ->default(true),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginated([25, 50])
            ->columns([
                Tables\Columns\ImageColumn::make('thumbnail_url')
                    ->label('Image')
                    ->extraImgAttributes(['loading' => 'lazy', 'width' => 48, 'height' => 48])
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
                Tables\Columns\TextColumn::make('category')->badge()->sortable()->visibleFrom('md'),
                Tables\Columns\TextColumn::make('standard_price')
                    ->label('Standard Price')
                    ->money('BDT')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->visibleFrom('md')
                    ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier()),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')
                    ->options(fn () => ProductCategory::query()
                        ->orderBy('name')
                        ->pluck('name', 'name')),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active Status')
                    ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier()),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('toggle_active')
                    ->label(fn (ProductCatalog $record): string => $record->is_active ? 'Archive' : 'Activate')
                    ->color(fn (ProductCatalog $record): string => $record->is_active ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => (bool) auth()->user()?->isAdminTier())
                    ->action(function (ProductCatalog $record): void {
                        $record->update(['is_active' => ! $record->is_active]);

                        app(ActivityLogger::class)->log(
                            'CATALOG_STATUS_CHANGED',
                            "Set model [{$record->model_code}] active status to ".($record->is_active ? 'active' : 'archived').'.',
                            auth()->user(),
                            'products_catalog',
                            $record->id
                        );
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductCatalogs::route('/'),
            'create' => Pages\CreateProductCatalog::route('/create'),
            'edit' => Pages\EditProductCatalog::route('/{record}/edit'),
        ];
    }
}
