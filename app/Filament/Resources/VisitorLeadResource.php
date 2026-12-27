<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VisitorLeadResource\Pages;
use App\Models\ProductCatalog;
use App\Models\VisitorLead;
use App\Rules\BangladeshPhoneRule;
use App\Support\BangladeshPhone;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class VisitorLeadResource extends Resource
{
    protected static ?string $model = VisitorLead::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-plus';

    protected static ?string $navigationLabel = 'Visitor Leads';

    protected static ?string $navigationGroup = 'Showroom Operations';

    protected static ?int $navigationSort = 44;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('showroomManager');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Showroom Visitor Lead')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('visitor_name')
                            ->label('Visitor Name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('phone')
                            ->label('Phone (01XXXXXXXXX)')
                            ->tel()
                            ->extraInputAttributes(['inputmode' => 'tel'])
                            ->required()
                            ->maxLength(30)
                            ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                            ->rules([new BangladeshPhoneRule]),
                        Forms\Components\TextInput::make('interested_model')
                            ->label('Interested Model / Category')
                            ->datalist(fn () => ProductCatalog::query()
                                ->where('is_active', true)
                                ->pluck('model_name')
                                ->all())
                            ->maxLength(255),
                        Forms\Components\DatePicker::make('follow_up_date')
                            ->label('Follow-Up Date')
                            ->native(false)
                            ->closeOnDateSelection(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Visit Notes')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('visitor_name')->searchable()->weight('bold'),
                        Tables\Columns\TextColumn::make('phone')->size('xs')->color('gray')->searchable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('interested_model')->searchable()->placeholder('—'),
                        Tables\Columns\TextColumn::make('follow_up_date')->date('d M Y')->size('xs')->color('gray')->sortable()->placeholder('—'),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('notes')->limit(40)->size('xs')->color('gray')->placeholder('—')->visibleFrom('md'),
                ])->from('md'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->button()->size('sm'),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVisitorLeads::route('/'),
            'create' => Pages\CreateVisitorLead::route('/create'),
            'edit' => Pages\EditVisitorLead::route('/{record}/edit'),
        ];
    }
}
