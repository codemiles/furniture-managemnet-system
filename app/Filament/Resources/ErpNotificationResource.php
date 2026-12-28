<?php

namespace App\Filament\Resources;

use App\Filament\Pages\Backups;
use App\Filament\Resources\ErpNotificationResource\Pages;
use App\Models\ErpNotification;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\NotificationService;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ErpNotificationResource extends Resource
{
    protected static ?string $model = ErpNotification::class;

    protected static ?string $navigationIcon = 'heroicon-o-bell';

    protected static ?string $navigationLabel = 'Notifications';

    protected static ?string $modelLabel = 'Notification';

    protected static ?string $pluralModelLabel = 'Notifications';

    protected static ?string $navigationGroup = 'Workspace';

    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()->where(function (Builder $q) use ($user): void {
            $q->where('recipient_user_id', $user?->id)
                ->orWhere(function (Builder $roleQ) use ($user): void {
                    $roleQ->whereNull('recipient_user_id')
                        ->where('recipient_role', $user?->role?->value);
                });
        });
    }

    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        $attrKey = '_erp_unread_badge_'.$user->id;
        if (request()->attributes->has($attrKey)) {
            $unread = (int) request()->attributes->get($attrKey);
        } else {
            $unread = app(NotificationService::class)->unreadCountForUser($user);
            request()->attributes->set($attrKey, $unread);
        }

        return $unread > 0 ? (string) $unread : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginated([25, 50])
            ->recordClasses(fn (ErpNotification $record): string => $record->is_read
                ? 'erp-notif-row-read'
                : 'erp-notif-row-unread')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('title')
                            ->weight(fn (ErpNotification $record): string => $record->is_read ? 'medium' : 'bold')
                            ->badge()
                            ->color(function (ErpNotification $record): string {
                                if ($record->is_read) {
                                    return 'gray';
                                }

                                $title = strtolower($record->title);

                                return match (true) {
                                    str_contains($title, 'cancel'), str_contains($title, 'stop-work'), str_contains($title, 'low stock') => 'danger',
                                    str_contains($title, 'new production order'), str_contains($title, 'new order') => 'warning',
                                    default => 'primary',
                                };
                            })
                            ->searchable(),
                        Tables\Columns\TextColumn::make('message')
                            ->wrap()
                            ->size('sm')
                            ->weight(fn (ErpNotification $record): string => $record->is_read ? 'normal' : 'semibold')
                            ->color(fn (ErpNotification $record): ?string => $record->is_read ? 'gray' : null)
                            ->searchable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('is_read')
                            ->label('State')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Read' : 'New')
                            ->color(fn (bool $state): string => $state ? 'gray' : 'warning')
                            ->icon(fn (bool $state): string => $state ? 'heroicon-m-check' : 'heroicon-m-bell-alert'),
                        Tables\Columns\TextColumn::make('created_at')
                            ->label('Time (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M, h:i A')
                            ->size('xs')
                            ->color('gray'),
                    ])->space(1)->grow(false),
                ])->from('md'),
            ])
            ->recordAction(fn (ErpNotification $record): ?string => self::resolveTargetUrl($record) !== null ? 'open_target' : null)
            ->actions([
                Tables\Actions\Action::make('open_target')
                    ->label(fn (ErpNotification $record): string => $record->entity_type === 'order' ? 'View Order' : 'Open')
                    ->button()
                    ->size('sm')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('primary')
                    ->visible(fn (ErpNotification $record): bool => self::resolveTargetUrl($record) !== null)
                    ->action(function (ErpNotification $record) {
                        if (! $record->is_read) {
                            $record->update(['is_read' => true, 'read_at' => now()]);
                        }

                        $url = self::resolveTargetUrl($record);

                        return $url ? redirect()->to($url) : null;
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('mark_read')
                        ->label('Mark Read')
                        ->color('gray')
                        ->visible(fn (ErpNotification $record): bool => ! $record->is_read)
                        ->action(fn (ErpNotification $record) => $record->update(['is_read' => true, 'read_at' => now()])),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function resolveTargetUrl(ErpNotification $record): ?string
    {
        $entityType = strtolower((string) $record->entity_type);
        $entityId = $record->entity_id;

        if ($entityType === 'internal_note' && $entityId) {
            $order = Order::query()->find($entityId);
            if ($order && Gate::allows('view', $order)) {
                return OrderResource::getUrl('view', ['record' => $order]).'#internal-notes';
            }

            return null;
        }

        if (in_array($entityType, ['order', 'change_request', 'servicing', 'delivery_reminder'], true) && $entityId) {
            $order = Order::query()->find($entityId);
            if ($order && Gate::allows('view', $order)) {
                return OrderResource::getUrl('view', ['record' => $order]);
            }

            return null;
        }

        if ($entityType === 'raw_material' && Gate::allows('viewAny', RawMaterial::class)) {
            return RawMaterialResource::getUrl('index');
        }

        if (in_array($entityType, ['khata', 'khata_log'], true) && Gate::allows('viewAny', KhataLog::class)) {
            return KhataLogResource::getUrl('index');
        }

        if (in_array($entityType, ['user', 'security'], true) && $entityId) {
            $user = User::query()->find($entityId);
            if ($user && Gate::allows('update', $user)) {
                return UserResource::getUrl('edit', ['record' => $user]);
            }
        }

        if ($entityType === 'backup' && Backups::canAccess()) {
            return Backups::getUrl();
        }

        if ($entityType === 'deploy') {
            return url('/erp').'?erp_refresh=1';
        }

        return null;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListErpNotifications::route('/'),
        ];
    }
}
