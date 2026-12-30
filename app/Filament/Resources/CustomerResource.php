<?php

namespace App\Filament\Resources;

use App\Enums\UserRole;
use App\Filament\Resources\CustomerResource\Pages;
use App\Models\Customer;
use App\Rules\BangladeshPhoneRule;
use App\Support\BangladeshPhone;
use App\Support\WhatsappLink;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Catalog & Customers';

    protected static ?int $navigationSort = 21;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user?->isRole(UserRole::SalesManager)) {
            $query->where(function (Builder $q) use ($user): void {
                $q->where('created_by_id', $user->id)
                    ->orWhereHas('orders', fn (Builder $oq) => $oq->where('sales_manager_id', $user->id));
            });
        }

        return $query;
    }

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
                            ->tel()
                            ->extraInputAttributes(['inputmode' => 'tel'])
                            ->placeholder('01XXXXXXXXX')
                            ->required()
                            ->maxLength(30)
                            ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                            ->unique(ignoreRecord: true)
                            ->rules([new BangladeshPhoneRule]),
                        Forms\Components\TextInput::make('alt_phone')
                            ->label('Secondary Phone (Optional)')
                            ->tel()
                            ->extraInputAttributes(['inputmode' => 'tel'])
                            ->placeholder('01XXXXXXXXX')
                            ->maxLength(30)
                            ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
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
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('full_name')
                            ->label('Name')
                            ->weight('bold')
                            ->searchable()
                            ->sortable(),
                        Tables\Columns\TextColumn::make('customer_code')
                            ->label('Customer ID')
                            ->size('xs')
                            ->color('gray')
                            ->searchable()
                            ->sortable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('primary_phone')
                            ->label('Phone / WhatsApp')
                            ->icon('heroicon-o-chat-bubble-left-right')
                            ->color('success')
                            ->url(fn (Customer $record): ?string => WhatsappLink::buildUrl($record->primary_phone), shouldOpenInNewTab: true)
                            ->searchable(),
                        Tables\Columns\TextColumn::make('alt_phone')
                            ->label('Secondary Phone')
                            ->size('xs')
                            ->color('gray')
                            ->placeholder('—')
                            ->searchable()
                            ->visibleFrom('md'),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('created_at')
                        ->label('Created (Dhaka)')
                        ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                        ->dateTime('d M Y')
                        ->size('xs')
                        ->color('gray')
                        ->sortable()
                        ->visibleFrom('md'),
                ])->from('md'),
            ])
            ->filters([])
            ->actions([
                Tables\Actions\ViewAction::make()->button()->size('sm'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make(),
                ]),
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
