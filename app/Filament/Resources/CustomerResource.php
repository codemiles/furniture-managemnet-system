<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CustomerResource\Pages;
use App\Models\Customer;
use App\Rules\BangladeshPhoneRule;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Catalog & Customers';

    protected static ?int $navigationSort = 21;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Customer Information')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('customer_code')
                            ->label('Customer ID')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('Auto-generated (CUST-XXXX)')
                            ->visibleOn('edit'),
                        Forms\Components\TextInput::make('full_name')
                            ->label('Name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('primary_phone')
                            ->label('Phone / WhatsApp')
                            ->placeholder('01XXXXXXXXX')
                            ->required()
                            ->maxLength(11)
                            ->unique(ignoreRecord: true)
                            ->rules([new BangladeshPhoneRule]),
                        Forms\Components\TextInput::make('alt_phone')
                            ->label('Secondary Phone (Optional)')
                            ->placeholder('01XXXXXXXXX')
                            ->maxLength(11)
                            ->nullable()
                            ->rules([new BangladeshPhoneRule]),
                        Forms\Components\TextInput::make('email')
                            ->label('Email (Optional)')
                            ->email()
                            ->nullable()
                            ->maxLength(255),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('customer_code')
                    ->label('Customer ID')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('full_name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('primary_phone')
                    ->label('Phone / WhatsApp')
                    ->searchable(),
                Tables\Columns\TextColumn::make('alt_phone')
                    ->label('Secondary Phone')
                    ->placeholder('—')
                    ->searchable()
                    ->visibleFrom('md'),
                Tables\Columns\TextColumn::make('email')
                    ->label('Email')
                    ->placeholder('—')
                    ->searchable()
                    ->visibleFrom('md'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created (Dhaka)')
                    ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                    ->dateTime('d M Y, h:i A')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }
}
