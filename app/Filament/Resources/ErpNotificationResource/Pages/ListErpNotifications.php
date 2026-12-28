<?php

namespace App\Filament\Resources\ErpNotificationResource\Pages;

use App\Filament\Resources\ErpNotificationResource;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Support\ErpDate;
use App\Support\NotificationPresenter;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class ListErpNotifications extends ListRecords
{
    protected static string $resource = ErpNotificationResource::class;

    protected static string $view = 'filament.resources.erp-notification-resource.pages.list-erp-notifications';

    #[Url(except: 'all')]
    public string $filterTab = 'all';

    public int $perPageCount = 20;

    public ?int $previousMaxUnreadId = null;

    public function mount(): void
    {
        parent::mount();

        $this->previousMaxUnreadId = ErpNotificationResource::getEloquentQuery()
            ->where('is_read', false)
            ->max('id');
    }

    public function getTitle(): string
    {
        return 'Notifications';
    }

    #[On('erp-refresh-notifications')]
    public function refreshLiveNotifications(): void
    {
        // Re-renders the list & counts when live polling detects a new alert.
        // Any unread notification with id > $this->previousMaxUnreadId plays the 1s soft highlight once.
    }

    public function setFilterTab(string $tab): void
    {
        $this->filterTab = in_array($tab, ['all', 'unread'], true) ? $tab : 'all';
        $this->perPageCount = 20;
    }

    public function loadMore(): void
    {
        $this->perPageCount += 20;
    }

    public function markAllRead(): void
    {
        ErpNotificationResource::getEloquentQuery()
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        $this->dispatch('erp-unread-count-updated', count: 0);
    }

    public function toggleRead(int $notificationId): void
    {
        /** @var ErpNotification|null $record */
        $record = ErpNotificationResource::getEloquentQuery()
            ->whereKey($notificationId)
            ->first();

        if (! $record) {
            return;
        }

        $nextRead = ! $record->is_read;
        $record->update([
            'is_read' => $nextRead,
            'read_at' => $nextRead ? now() : null,
        ]);

        $remainingUnread = ErpNotificationResource::getEloquentQuery()
            ->where('is_read', false)
            ->count();

        $this->dispatch('erp-unread-count-updated', count: $remainingUnread);
    }

    public function openNotification(int $notificationId): mixed
    {
        /** @var ErpNotification|null $record */
        $record = ErpNotificationResource::getEloquentQuery()
            ->whereKey($notificationId)
            ->first();

        if (! $record) {
            return null;
        }

        if (! $record->is_read) {
            $record->update(['is_read' => true, 'read_at' => now()]);
        }

        $remainingUnread = ErpNotificationResource::getEloquentQuery()
            ->where('is_read', false)
            ->count();

        $this->dispatch('erp-unread-count-updated', count: $remainingUnread);

        if (strtolower((string) $record->entity_type) === 'deploy') {
            $this->dispatch('erp-apply-app-update', url: url('/erp'));

            return null;
        }

        $url = ErpNotificationResource::resolveTargetUrl($record);
        if ($url) {
            return $this->redirect($url);
        }

        return null;
    }

    /**
     * @return array{all: int, unread: int}
     */
    public function getCounts(): array
    {
        $base = ErpNotificationResource::getEloquentQuery();

        return [
            'all' => (clone $base)->count(),
            'unread' => (clone $base)->where('is_read', false)->count(),
        ];
    }

    /**
     * Returns NEW (all unread, newest first) and EARLIER (read, grouped Today / Yesterday / Older).
     *
     * @return array{
     *     newItems: Collection<int, ErpNotification>,
     *     earlierGroups: array<string, Collection<int, ErpNotification>>,
     *     hasMore: bool,
     *     isEmpty: bool
     * }
     */
    public function getNotificationSections(): array
    {
        $base = ErpNotificationResource::getEloquentQuery();

        $unreadQuery = (clone $base)->where('is_read', false)->orderByDesc('id');
        $totalUnread = (clone $unreadQuery)->count();

        if ($this->filterTab === 'unread') {
            $newItems = $unreadQuery->limit($this->perPageCount)->get();

            $ordersById = NotificationPresenter::loadOrdersFor($newItems);

            return [
                'newItems' => $newItems,
                'earlierGroups' => [],
                'ordersById' => $ordersById,
                'hasMore' => $totalUnread > $newItems->count(),
                'isEmpty' => $newItems->isEmpty(),
            ];
        }

        $newItems = $unreadQuery->limit($this->perPageCount)->get();
        $remainingBudget = max(0, $this->perPageCount - $newItems->count());

        $readQuery = (clone $base)->where('is_read', true)->orderByDesc('id');
        $totalRead = (clone $readQuery)->count();
        $readItems = $remainingBudget > 0 ? $readQuery->limit($remainingBudget)->get() : collect();

        $ordersById = NotificationPresenter::loadOrdersFor($newItems->concat($readItems));

        $nowDhaka = ErpDate::nowDhaka();
        $todayStr = $nowDhaka->toDateString();
        $yesterdayStr = $nowDhaka->copy()->subDay()->toDateString();

        $earlierGroups = [
            'Today' => collect(),
            'Yesterday' => collect(),
            'Older' => collect(),
        ];

        foreach ($readItems as $item) {
            $dateStr = $item->created_at ? ErpDate::toDhaka($item->created_at)->toDateString() : '';
            if ($dateStr === $todayStr) {
                $earlierGroups['Today']->push($item);
            } elseif ($dateStr === $yesterdayStr) {
                $earlierGroups['Yesterday']->push($item);
            } else {
                $earlierGroups['Older']->push($item);
            }
        }

        $earlierGroups = array_filter($earlierGroups, fn (Collection $col): bool => $col->isNotEmpty());

        return [
            'newItems' => $newItems,
            'earlierGroups' => $earlierGroups,
            'ordersById' => $ordersById,
            'hasMore' => ($totalUnread + $totalRead) > ($newItems->count() + $readItems->count()),
            'isEmpty' => $newItems->isEmpty() && count($earlierGroups) === 0,
        ];
    }

    /**
     * Present a notification in the unified readable format (eager-loaded orders, zero N+1).
     *
     * @param  Collection<int, Order>  $ordersById
     * @return array{title: string, line1: ?string, line2: ?string, line3: ?string, fallback: ?string, category: string, icon: string, tone: string}
     */
    public function presentNotification(ErpNotification $item, Collection $ordersById): array
    {
        return NotificationPresenter::present($item, $ordersById);
    }

    public function isFreshArrival(ErpNotification $item): bool
    {
        return ! $item->is_read
            && $this->previousMaxUnreadId !== null
            && $item->id > $this->previousMaxUnreadId;
    }

    /**
     * Classify notification into icon + soft tone based on entity_type & title.
     *
     * @return array{icon: string, tone: string}
     */
    public function classifyNotification(ErpNotification $item): array
    {
        $entity = strtolower((string) $item->entity_type);
        $title = strtolower((string) $item->title);

        if ($entity === 'delivery_reminder') {
            return ['icon' => 'clock', 'tone' => 'amber'];
        }
        if ($entity === 'backup' || str_contains($title, 'backup')) {
            return ['icon' => 'backup', 'tone' => 'rose'];
        }
        if (in_array($entity, ['user', 'security'], true) || str_contains($title, 'password') || str_contains($title, 'security')) {
            return ['icon' => 'security', 'tone' => 'rose'];
        }
        if ($entity === 'raw_material' || str_contains($title, 'stock')) {
            return ['icon' => 'stock', 'tone' => 'orange'];
        }
        if ($entity === 'servicing' || str_contains($title, 'servic')) {
            return ['icon' => 'servicing', 'tone' => 'orange'];
        }
        if (str_contains($title, 'cancel') || str_contains($title, 'stop-work') || str_contains($title, 'stop work')) {
            return ['icon' => 'cancelled', 'tone' => 'rose'];
        }
        if (str_contains($title, 'correction')) {
            return ['icon' => 'correction', 'tone' => 'rose'];
        }
        if (str_contains($title, 'payment') || str_contains($title, 'due') || str_contains($title, 'paid') || str_contains($title, 'khata')) {
            return ['icon' => 'payment', 'tone' => 'emerald'];
        }
        if (str_contains($title, 'deliver')) {
            return ['icon' => 'delivered', 'tone' => 'emerald'];
        }
        if (str_contains($title, 'ready')) {
            return ['icon' => 'ready', 'tone' => 'teal'];
        }
        if (str_contains($title, 'production') || str_contains($title, 'understood') || str_contains($title, 'polish') || str_contains($title, 'job')) {
            return ['icon' => 'production', 'tone' => 'indigo'];
        }
        if (str_contains($title, 'approv')) {
            return ['icon' => 'approved', 'tone' => 'blue'];
        }

        return ['icon' => 'new_order', 'tone' => 'amber'];
    }

    public function formatRelativeTime(ErpNotification $item): string
    {
        if (! $item->created_at) {
            return '';
        }

        $nowDhaka = ErpDate::nowDhaka();
        $dtDhaka = ErpDate::toDhaka($item->created_at);

        $diffMins = (int) $dtDhaka->diffInMinutes($nowDhaka);
        if ($diffMins < 1) {
            return 'Now';
        }
        if ($diffMins < 60) {
            return $diffMins.'m';
        }

        if ($dtDhaka->toDateString() === $nowDhaka->toDateString()) {
            $diffHours = max(1, (int) $dtDhaka->diffInHours($nowDhaka));

            return $diffHours.'h';
        }

        if ($dtDhaka->toDateString() === $nowDhaka->copy()->subDay()->toDateString()) {
            return 'Yesterday';
        }

        return $dtDhaka->format('d M');
    }
}
