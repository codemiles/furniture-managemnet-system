<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShowroomExpenseResource\Pages;
use App\Models\ShowroomExpense;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ShowroomExpenseResource extends Resource
{
    protected static ?string $model = ShowroomExpense::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationLabel = 'Petty Cash / Expenses';

    protected static ?string $modelLabel = 'Petty Cash / Expense';

    protected static ?string $pluralModelLabel = 'Petty Cash / Expenses';

    protected static ?string $navigationGroup = 'Showroom Operations';

    protected static ?int $navigationSort = 43;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('showroomManager');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Showroom Petty Cash Expense')
                    ->columns(2)
                    ->schema([
                        Forms\Components\DatePicker::make('expense_date')
                            ->label('Expense Date')
                            ->default(fn () => now(config('erp.display_timezone', 'Asia/Dhaka'))->toDateString())
                            ->required()
                            ->native(false)
                            ->closeOnDateSelection(),
                        Forms\Components\TextInput::make('expense_head')
                            ->label('Expense Head')
                            ->datalist(['Guest Tea & Snacks', 'Showroom Cleaning', 'Local Transport', 'Electricity / Utility', 'Stationery', 'Misc'])
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('amount')
                            ->label('Amount (BDT)')
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01')
                            ->prefix('BDT')
                            ->required(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes (Optional)')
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
                        Tables\Columns\TextColumn::make('expense_head')->searchable()->weight('bold'),
                        Tables\Columns\TextColumn::make('expense_date')->date('d M Y')->size('xs')->color('gray')->sortable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('amount')->money('BDT')->weight('semibold')->sortable(),
                        Tables\Columns\TextColumn::make('showroomManager.name')->label('Recorded By')->size('xs')->color('gray'),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('notes')->limit(40)->size('xs')->color('gray')->placeholder('—')->visibleFrom('md'),
                ])->from('md'),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShowroomExpenses::route('/'),
            'create' => Pages\CreateShowroomExpense::route('/create'),
        ];
    }
}
