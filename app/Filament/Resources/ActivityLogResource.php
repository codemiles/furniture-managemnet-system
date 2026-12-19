<?php

namespace App\Filament\Resources;

use App\Enums\UserRole;
use App\Filament\Resources\ActivityLogResource\Pages;
use App\Models\ActivityLog;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ActivityLogResource extends Resource
{
    protected static ?string $model = ActivityLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Activity Log (Append-Only)';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 11;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user:id,name');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginated([25, 50])
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('action_code')->label('Action')->badge()->searchable(),
                        Tables\Columns\TextColumn::make('action_summary')->label('Summary')->size('sm')->wrap()->searchable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('user.name')->label('Staff')->weight('medium')->placeholder('System / Guest')->searchable(),
                        Tables\Columns\TextColumn::make('created_at')
                            ->label('Time (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->size('xs')
                            ->color('gray')
                            ->sortable(),
                    ])->space(1)->grow(false),
                ])->from('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('user_role')
                    ->options(collect(UserRole::cases())->mapWithKeys(fn (UserRole $r): array => [$r->value => $r->label()])->all()),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListActivityLogs::route('/'),
        ];
    }
}
