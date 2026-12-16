<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Services\AnalyticsService;
use App\Support\ErpDate;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class OverdueOrders extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationLabel = 'Overdue Orders';

    protected static ?string $navigationGroup = 'Executive & Reports';

    protected static ?int $navigationSort = 50;

    protected static string $view = 'filament.pages.overdue-orders';

    public static function canAccess(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::ShowroomManager], true);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(AnalyticsService::class)->getOverdueOrdersCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function table(Table $table): Table
    {
        $todayDhaka = ErpDate::nowDhaka()->startOfDay();

        return $table
            ->query(app(AnalyticsService::class)->getOverdueOrdersQuery())
            ->columns([
                Tables\Columns\TextColumn::make('invoice_no')->label('Invoice')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('customer.full_name')->label('Customer')->searchable(),
                Tables\Columns\TextColumn::make('models_summary')
                    ->label('Models')
                    ->state(fn (Order $record): string => $record->items->map(fn ($i) => "{$i->model_name_snapshot} ×{$i->quantity}")->implode(', ')),
                Tables\Columns\TextColumn::make('expected_delivery_date')->label('Expected Date')->date('d M Y'),
                Tables\Columns\TextColumn::make('days_overdue')
                    ->label('Days Overdue')
                    ->state(fn (Order $record): string => ErpDate::dhakaDaysPast($record->expected_delivery_date, $todayDhaka).' day(s)')
                    ->badge()
                    ->color('danger'),
                Tables\Columns\TextColumn::make('handler')
                    ->label('Current Handler')
                    ->state(fn (Order $record): string => $record->currentHandlerLabel())
                    ->badge(),
                Tables\Columns\TextColumn::make('due_amount')->label('Due')->money('BDT'),
            ])
            ->actions([
                Tables\Actions\Action::make('view')
                    ->label('Open')
                    ->url(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
