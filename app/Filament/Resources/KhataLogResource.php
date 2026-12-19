<?php

namespace App\Filament\Resources;

use App\Filament\Resources\KhataLogResource\Pages;
use App\Models\KhataLog;
use App\Services\ActivityLogger;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class KhataLogResource extends Resource
{
    protected static ?string $model = KhataLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationLabel = 'Daily Khata Logs';

    protected static ?string $navigationGroup = 'Inventory & Factory Ops';

    protected static ?int $navigationSort = 42;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['factoryManager', 'verifiedBy']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Daily Khata Entry')
                    ->columns(2)
                    ->schema([
                        Forms\Components\DatePicker::make('entry_date')
                            ->label('Entry Date')
                            ->default(fn () => now(config('erp.display_timezone', 'Asia/Dhaka'))->toDateString())
                            ->required()
                            ->native(false)
                            ->closeOnDateSelection(),
                        Forms\Components\Select::make('category')
                            ->options([
                                'Mistri Hajira / Labor' => 'Mistri Hajira / Labor',
                                'Daily Bazar & Misc Expense' => 'Daily Bazar & Misc Expense',
                                'Wood Measurement / Map' => 'Wood Measurement / Map',
                                'Other Khata Notes' => 'Other Khata Notes',
                            ])
                            ->required(),
                        Forms\Components\TextInput::make('total_amount')
                            ->label('Total Amount (BDT — Optional)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->nullable(),
                        Forms\Components\Textarea::make('short_note')
                            ->label('Short Note')
                            ->rows(2),
                        Forms\Components\FileUpload::make('photo_urls')
                            ->label('Khata Page Photos')
                            ->image()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->multiple()
                            ->required()
                            ->minFiles(1)
                            ->disk('local')
                            ->directory('khata-photos')
                            ->visibility('private')
                            ->maxSize(15360)
                            ->imageResizeTargetWidth('1600')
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
                        Tables\Columns\TextColumn::make('category')->badge()->sortable(),
                        Tables\Columns\TextColumn::make('entry_date')->date('d M Y')->size('xs')->color('gray')->sortable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('total_amount')
                            ->label('Amount')
                            ->money('BDT')
                            ->weight('semibold')
                            ->placeholder('—')
                            ->sortable(),
                        Tables\Columns\TextColumn::make('factoryManager.name')->label('Uploaded By')->size('xs')->color('gray'),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('is_verified_by_admin')
                            ->label('Verified')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Verified' : 'Pending')
                            ->color(fn (bool $state): string => $state ? 'success' : 'warning'),
                        Tables\Columns\TextColumn::make('short_note')->limit(35)->size('xs')->color('gray')->placeholder('—')->visibleFrom('md'),
                    ])->space(1),
                ])->from('md'),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_verified_by_admin')->label('Verified by Admin'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->button()->size('sm'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\Action::make('verify_khata')
                        ->label('Verify')
                        ->color('success')
                        ->icon('heroicon-o-check-badge')
                        ->requiresConfirmation()
                        ->visible(fn (KhataLog $record): bool => Gate::allows('verify', $record))
                        ->action(function (KhataLog $record): void {
                            $record->update([
                                'is_verified_by_admin' => true,
                                'verified_by_id' => auth()->id(),
                                'verified_at' => now(),
                            ]);

                            app(ActivityLogger::class)->log(
                                'KHATA_VERIFIED',
                                "Verified khata entry #{$record->id} ({$record->category}, BDT ".($record->total_amount ?? '0.00').').',
                                auth()->user(),
                                'khata_log',
                                $record->id
                            );

                            Notification::make()->title('Khata entry verified.')->success()->send();
                        }),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Khata Entry Details')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Infolists\Components\TextEntry::make('entry_date')->date('d M Y'),
                        Infolists\Components\TextEntry::make('category')->badge(),
                        Infolists\Components\TextEntry::make('total_amount')->money('BDT')->placeholder('—'),
                        Infolists\Components\TextEntry::make('factoryManager.name')->label('Uploaded By'),
                        Infolists\Components\IconEntry::make('is_verified_by_admin')->label('Verified by Admin')->boolean(),
                        Infolists\Components\TextEntry::make('verifiedBy.name')->label('Verified By')->placeholder('Pending'),
                        Infolists\Components\TextEntry::make('short_note')->columnSpanFull()->placeholder('—'),
                        Infolists\Components\TextEntry::make('photo_urls')
                            ->label('Uploaded Khata Scans')
                            ->formatStateUsing(function (KhataLog $record): string {
                                $count = count($record->photo_urls ?? []);

                                return $count === 0 ? 'None' : "{$count} page photo(s) uploaded (view below)";
                            })
                            ->columnSpanFull(),
                        Infolists\Components\ViewEntry::make('photo_gallery')
                            ->label('Photos')
                            ->view('filament.infolists.khata-photos')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListKhataLogs::route('/'),
            'create' => Pages\CreateKhataLog::route('/create'),
            'view' => Pages\ViewKhataLog::route('/{record}'),
            'edit' => Pages\EditKhataLog::route('/{record}/edit'),
        ];
    }
}
