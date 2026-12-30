<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Support\DeliveryCountdown;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\InvoiceDeliveryStatus;
use App\Support\OrderStatusPresentation;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Livewire\Attributes\Url;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected static string $view = 'filament.resources.order-resource.pages.list-orders';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'delivery_soonest')]
    public string $sort = 'delivery_soonest';

    #[Url(as: 'activeTab', except: 'active')]
    public string $statusChip = 'active';

    #[Url(except: '')]
    public string $paymentFilter = '';

    #[Url(except: '')]
    public string $sourceFilter = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    #[Url(except: '')]
    public string $salespersonFilter = '';

    // Super Admin soft-delete confirmation modal state
    public ?int $deleteModalOrderId = null;

    public string $deleteModalInvoiceNo = '';

    public string $deleteReason = '';

    public string $deleteConfirmInvoice = '';

    public ?string $deleteModalError = null;

    public function getTitle(): string
    {
        return 'Orders';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSalespersonFilter(): void
    {
        $this->resetPage();
    }

    public function setStatusChip(string $chip): void
    {
        $this->statusChip = $chip !== '' ? $chip : 'active';
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['delivery_soonest', 'newest', 'highest_due', 'oldest'];
        if (! $this->canSeeMoney() && $sort === 'highest_due') {
            $sort = 'delivery_soonest';
        }
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'delivery_soonest';
        $this->resetPage();
    }

    public function applySheetFilters(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusChip = 'active';
        $this->paymentFilter = '';
        $this->sourceFilter = '';
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->salespersonFilter = '';
        $this->sort = 'delivery_soonest';
        $this->resetPage();
    }

    public function clearSheetFilters(): void
    {
        $this->paymentFilter = '';
        $this->sourceFilter = '';
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->salespersonFilter = '';
        $this->resetPage();
    }

    public function isSuperAdmin(): bool
    {
        return auth()->user()?->isRole(UserRole::SuperAdmin) === true;
    }

    /**
     * @return array{text: string, tone: string, kind: string, days: ?int}|null
     */
    public function deliveryCountdown(Order $order): ?array
    {
        return DeliveryCountdown::forOrder($order);
    }

    public function openDeleteOrder(int $orderId): void
    {
        abort_unless($this->isSuperAdmin(), 403);

        $order = Order::query()->findOrFail($orderId);
        $this->deleteModalOrderId = $order->id;
        $this->deleteModalInvoiceNo = (string) $order->invoice_no;
        $this->deleteReason = '';
        $this->deleteConfirmInvoice = '';
        $this->deleteModalError = null;
    }

    public function closeDeleteOrder(): void
    {
        $this->deleteModalOrderId = null;
        $this->deleteModalInvoiceNo = '';
        $this->deleteReason = '';
        $this->deleteConfirmInvoice = '';
        $this->deleteModalError = null;
    }

    public function confirmDeleteOrder(): void
    {
        abort_unless($this->isSuperAdmin(), 403);

        if (! $this->deleteModalOrderId) {
            return;
        }

        try {
            $order = Order::query()->findOrFail($this->deleteModalOrderId);
            app(OrderWorkflowService::class)->softDeleteOrderBySuperAdmin(
                auth()->user(),
                $order,
                $this->deleteReason,
                $this->deleteConfirmInvoice,
            );

            $inv = $this->deleteModalInvoiceNo;
            $this->closeDeleteOrder();

            Notification::make()
                ->title("Order {$inv} deleted.")
                ->success()
                ->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            $this->deleteModalError = $e->getMessage();
        }
    }

    public function restoreDeletedOrder(int $orderId): void
    {
        abort_unless($this->isSuperAdmin(), 403);

        try {
            $restored = app(OrderWorkflowService::class)->restoreOrderBySuperAdmin(auth()->user(), $orderId);

            Notification::make()
                ->title("Order {$restored->invoice_no} restored.")
                ->success()
                ->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->title('Cannot Restore Order')->body($e->getMessage())->danger()->send();
        }
    }

    public function isFactoryManager(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) === true;
    }

    public function canSeeMoney(): bool
    {
        return ! $this->isFactoryManager();
    }

    public function canCreateOrder(): bool
    {
        return auth()->user()?->can('create', Order::class) ?? false;
    }

    public function canFilterSalesperson(): bool
    {
        return auth()->user() !== null && ! auth()->user()->isRole(UserRole::SalesManager);
    }

    public function getActiveFilterCount(): int
    {
        $count = 0;
        if ($this->canSeeMoney() && $this->paymentFilter !== '') {
            $count++;
        }
        if ($this->canSeeMoney() && $this->sourceFilter !== '') {
            $count++;
        }
        if ($this->dateFrom !== '' || $this->dateTo !== '') {
            $count++;
        }
        if ($this->canFilterSalesperson() && $this->salespersonFilter !== '') {
            $count++;
        }

        return $count;
    }

    public function hasActiveSearchOrSheetFilter(): bool
    {
        return trim($this->search) !== '' || $this->getActiveFilterCount() > 0;
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'newest' => 'Newest',
            'highest_due' => 'Highest due',
            'oldest' => 'Oldest',
            default => 'Nearest delivery',
        };
    }

    public function getOverdueCount(): int
    {
        return (int) (clone $this->baseOrderQuery())
            ->overdue(ErpDate::nowDhaka()->toDateString())
            ->count();
    }

    /**
     * Removable chips for active filter-sheet selections (including "Order taken by").
     *
     * @return array<int, array{key: string, label: string}>
     */
    public function getActiveFilterChips(): array
    {
        $chips = [];

        if ($this->canFilterSalesperson() && $this->salespersonFilter !== '') {
            $name = User::query()->whereKey((int) $this->salespersonFilter)->value('name');
            $chips[] = [
                'key' => 'salespersonFilter',
                'label' => 'Taken by: '.($name ?: 'Staff'),
            ];
        }

        if ($this->canSeeMoney() && $this->paymentFilter !== '') {
            $enum = PaymentStatus::tryFrom($this->paymentFilter);
            $chips[] = [
                'key' => 'paymentFilter',
                'label' => 'Payment: '.($enum?->label() ?? $this->paymentFilter),
            ];
        }

        if ($this->canSeeMoney() && $this->sourceFilter !== '') {
            $enum = FulfillmentSource::tryFrom($this->sourceFilter);
            $chips[] = [
                'key' => 'sourceFilter',
                'label' => 'Source: '.($enum?->label() ?? $this->sourceFilter),
            ];
        }

        if ($this->dateFrom !== '' || $this->dateTo !== '') {
            $rangeLabel = trim(($this->dateFrom ?: '…').' → '.($this->dateTo ?: '…'));
            $chips[] = [
                'key' => 'dateRange',
                'label' => 'Date: '.$rangeLabel,
            ];
        }

        return $chips;
    }

    public function removeFilterChip(string $key): void
    {
        if ($key === 'dateRange') {
            $this->dateFrom = '';
            $this->dateTo = '';
        } elseif (in_array($key, ['salespersonFilter', 'paymentFilter', 'sourceFilter'], true)) {
            $this->{$key} = '';
        }

        $this->resetPage();
    }

    /**
     * Staff who have taken orders (plus Sales/Showroom staff), with exact order counts.
     *
     * @return array<int, array{id: int, name: string, count: int}>
     */
    public function getSalespersonOptions(): array
    {
        if (! $this->canFilterSalesperson()) {
            return [];
        }

        $counts = (clone $this->baseOrderQuery())
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('sales_manager_id')
            ->selectRaw('sales_manager_id, COUNT(*) as aggregate')
            ->groupBy('sales_manager_id')
            ->pluck('aggregate', 'sales_manager_id')
            ->all();

        $userIds = array_map('intval', array_keys($counts));

        $users = User::query()
            ->where(function (Builder $q) use ($userIds): void {
                $q->whereIn('role', [UserRole::SalesManager->value, UserRole::ShowroomManager->value]);
                if ($userIds !== []) {
                    $q->orWhereIn('id', $userIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return $users
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'count' => (int) ($counts[$u->id] ?? 0),
            ])
            ->filter(fn (array $row): bool => $row['count'] > 0 || (string) $row['id'] === $this->salespersonFilter)
            ->values()
            ->all();
    }

    /**
     * @return array{key: string, label: string, tone: string, icon: string}
     */
    public function statusBadge(Order $order): array
    {
        return OrderStatusPresentation::forOrder($order);
    }

    public function statusIconSvg(string $icon): string
    {
        return OrderStatusPresentation::svgPath($icon);
    }

    /**
     * Workflow step filter tabs with counts for every role.
     * Factory Manager also sees later steps (Polish Running, Ready to Deliver, Delivered).
     *
     * @return array<int, array{key: string, label: string, count: int, always_show?: bool}>
     */
    public function getStatusChips(): array
    {
        $base = $this->baseOrderQuery();
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        $statusCounts = (clone $base)
            ->selectRaw('internal_status, COUNT(*) as aggregate')
            ->groupBy('internal_status')
            ->pluck('aggregate', 'internal_status')
            ->all();

        $activeCount = (clone $base)->activeList($todayDhaka)->count();
        $overdueCount = (clone $base)->overdue($todayDhaka)->count();

        $approvedNotUnderstood = (clone $base)
            ->where('internal_status', OrderStatus::OrderApproved->value)
            ->whereNull('factory_understood_at')
            ->count();

        $understoodCount = (clone $base)
            ->where('internal_status', OrderStatus::OrderApproved->value)
            ->whereNotNull('factory_understood_at')
            ->count();

        $allCount = (int) array_sum($statusCounts);

        if ($this->isFactoryManager()) {
            $candidates = [
                ['key' => 'active', 'label' => 'Active', 'count' => $activeCount, 'always_show' => true],
                ['key' => 'overdue', 'label' => 'Overdue', 'count' => $overdueCount, 'always_show' => false],
                ['key' => 'approved', 'label' => 'Order Approved', 'count' => $approvedNotUnderstood, 'always_show' => false],
                ['key' => 'understood', 'label' => 'Understood', 'count' => $understoodCount, 'always_show' => false],
                ['key' => 'in_production', 'label' => 'Production Started', 'count' => (int) ($statusCounts[OrderStatus::InProduction->value] ?? 0), 'always_show' => false],
                ['key' => 'production_done', 'label' => 'Production Done', 'count' => (int) ($statusCounts[OrderStatus::ProductionDone->value] ?? 0), 'always_show' => false],
                ['key' => 'polish', 'label' => 'Polish Running', 'count' => (int) ($statusCounts[OrderStatus::PolishRunning->value] ?? 0), 'always_show' => false],
                ['key' => 'ready', 'label' => 'Ready to Deliver', 'count' => (int) ($statusCounts[OrderStatus::ReadyToDelivery->value] ?? 0), 'always_show' => false],
                ['key' => 'delivered', 'label' => 'Delivered', 'count' => (int) ($statusCounts[OrderStatus::Delivered->value] ?? 0), 'always_show' => false],
                ['key' => 'servicing', 'label' => 'Servicing', 'count' => (int) ($statusCounts[OrderStatus::ServicingRequired->value] ?? 0), 'always_show' => false],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => (int) ($statusCounts[OrderStatus::Cancelled->value] ?? 0), 'always_show' => false],
                ['key' => 'all', 'label' => 'All', 'count' => $allCount, 'always_show' => false],
            ];
        } else {
            $invPart = InvoiceDeliveryStatus::partitionOrderIds($base);

            $candidates = [
                ['key' => 'active', 'label' => 'Active', 'count' => $activeCount, 'always_show' => true],
                ['key' => 'overdue', 'label' => 'Overdue', 'count' => $overdueCount, 'always_show' => false],
                ['key' => 'pending', 'label' => 'Pending Approval', 'count' => (int) ($statusCounts[OrderStatus::PendingApproval->value] ?? 0), 'always_show' => false],
                ['key' => 'invoice_not_sent', 'label' => 'Invoice not sent', 'count' => count($invPart['not_sent_ids']), 'always_show' => false],
                ['key' => 'correction', 'label' => 'Correction Needed', 'count' => (int) ($statusCounts[OrderStatus::CorrectionNeeded->value] ?? 0), 'always_show' => false],
                ['key' => 'approved', 'label' => 'Order Approved', 'count' => $approvedNotUnderstood, 'always_show' => false],
                ['key' => 'understood', 'label' => 'Understood', 'count' => $understoodCount, 'always_show' => false],
                ['key' => 'in_production', 'label' => 'Production Started', 'count' => (int) ($statusCounts[OrderStatus::InProduction->value] ?? 0), 'always_show' => false],
                ['key' => 'production_done', 'label' => 'Production Done', 'count' => (int) ($statusCounts[OrderStatus::ProductionDone->value] ?? 0), 'always_show' => false],
                ['key' => 'polish', 'label' => 'Polish Running', 'count' => (int) ($statusCounts[OrderStatus::PolishRunning->value] ?? 0), 'always_show' => false],
                ['key' => 'ready', 'label' => 'Ready to Deliver', 'count' => (int) ($statusCounts[OrderStatus::ReadyToDelivery->value] ?? 0), 'always_show' => false],
                ['key' => 'invoice_sent', 'label' => 'Invoice sent', 'count' => count($invPart['sent_ids']), 'always_show' => false],
                ['key' => 'delivered', 'label' => 'Delivered', 'count' => (int) ($statusCounts[OrderStatus::Delivered->value] ?? 0), 'always_show' => false],
                ['key' => 'servicing', 'label' => 'Servicing', 'count' => (int) ($statusCounts[OrderStatus::ServicingRequired->value] ?? 0), 'always_show' => false],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => (int) ($statusCounts[OrderStatus::Cancelled->value] ?? 0), 'always_show' => false],
                ['key' => 'all', 'label' => 'All', 'count' => $allCount, 'always_show' => false],
            ];

            if ($this->isSuperAdmin()) {
                $deletedCount = Order::onlyTrashed()->count();
                $candidates[] = ['key' => 'deleted', 'label' => 'Deleted', 'count' => $deletedCount, 'always_show' => false];
            }
        }

        return array_values(array_filter(
            $candidates,
            fn (array $chip): bool => ($chip['always_show'] ?? false) || $chip['count'] > 0 || $chip['key'] === $this->statusChip
        ));
    }

    public function getOrders(): LengthAwarePaginator
    {
        if ($this->statusChip === 'deleted' && $this->isSuperAdmin()) {
            $query = Order::onlyTrashed()
                ->with(['customer:id,customer_code,full_name,primary_phone', 'items:id,order_id,model_name_snapshot,model_code_snapshot,quantity', 'salesManager:id,name']);
        } else {
            $query = $this->baseOrderQuery();
        }

        $todayDhaka = ErpDate::nowDhaka()->toDateString();
        $search = trim($this->search);

        // Status chip filter (unified across all roles, including legacy Factory aliases)
        // Note: When searching from the Active tab, search across all non-deleted orders so overdue/delivered orders are still found.
        match ($this->statusChip) {
            'active' => $search === '' ? $query->activeList($todayDhaka) : null,
            'pending' => $query->where('internal_status', OrderStatus::PendingApproval->value),
            'correction' => $query->where('internal_status', OrderStatus::CorrectionNeeded->value),
            'approved', 'new_jobs' => $query->where('internal_status', OrderStatus::OrderApproved->value)->whereNull('factory_understood_at'),
            'understood' => $query->where('internal_status', OrderStatus::OrderApproved->value)->whereNotNull('factory_understood_at'),
            'in_production' => $query->where('internal_status', OrderStatus::InProduction->value),
            'production_done', 'done' => $query->where('internal_status', OrderStatus::ProductionDone->value),
            'polish' => $query->where('internal_status', OrderStatus::PolishRunning->value),
            'ready' => $query->where('internal_status', OrderStatus::ReadyToDelivery->value),
            'delivered' => $query->where('internal_status', OrderStatus::Delivered->value),
            'servicing' => $query->where('internal_status', OrderStatus::ServicingRequired->value),
            'cancelled' => $query->where('internal_status', OrderStatus::Cancelled->value),
            'invoice_not_sent' => (function () use ($query): void {
                if ($this->isFactoryManager()) {
                    return;
                }
                $ids = InvoiceDeliveryStatus::partitionOrderIds($this->baseOrderQuery())['not_sent_ids'];
                $query->whereIn('orders.id', $ids === [] ? [-1] : $ids);
            })(),
            'invoice_sent' => (function () use ($query): void {
                if ($this->isFactoryManager()) {
                    return;
                }
                $ids = InvoiceDeliveryStatus::partitionOrderIds($this->baseOrderQuery())['sent_ids'];
                $query->whereIn('orders.id', $ids === [] ? [-1] : $ids);
            })(),
            'overdue' => $query->overdue($todayDhaka),
            default => null,
        };

        // Bottom-sheet filters
        if ($this->canSeeMoney() && $this->paymentFilter !== '') {
            $query->where('payment_status', $this->paymentFilter);
        }

        if ($this->canSeeMoney() && $this->sourceFilter !== '') {
            $query->where('fulfillment_source', $this->sourceFilter);
        }

        if ($this->canFilterSalesperson() && $this->salespersonFilter !== '') {
            $query->where('sales_manager_id', (int) $this->salespersonFilter);
        }

        if ($this->dateFrom !== '' || $this->dateTo !== '') {
            $from = $this->dateFrom !== '' ? $this->dateFrom : '2020-01-01';
            $to = $this->dateTo !== '' ? $this->dateTo : ErpDate::nowDhaka()->toDateString();
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            [$startUtc, $endUtc] = ErpDate::dhakaDateRangeToUtc($from, $to);
            $query->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        // Search invoice no, customer name, customer code, phone
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('invoice_no', 'like', '%'.$search.'%')
                    ->orWhereHas('customer', function (Builder $cq) use ($search): void {
                        $cq->where('full_name', 'like', '%'.$search.'%')
                            ->orWhere('customer_code', 'like', '%'.$search.'%')
                            ->orWhere('primary_phone', 'like', '%'.$search.'%')
                            ->orWhere('alt_phone', 'like', '%'.$search.'%');
                    });
            });
        }

        $effectiveSort = (! $this->canSeeMoney() && $this->sort === 'highest_due') ? 'delivery_soonest' : $this->sort;

        match ($effectiveSort) {
            'newest' => $query->orderByRaw('COALESCE(approved_at, created_at) DESC')->orderByDesc('id'),
            'highest_due' => $query->orderByDesc('due_amount')->orderByDesc('id'),
            'oldest' => $query->orderByRaw('COALESCE(approved_at, created_at) ASC')->orderBy('id'),
            default => $query
                ->orderByRaw('expected_delivery_date IS NULL ASC')
                ->orderBy('expected_delivery_date', 'asc')
                ->orderByRaw('COALESCE(approved_at, created_at) ASC')
                ->orderBy('id', 'asc'),
        };

        return $query->withCount(['visibleInternalNotes', 'unreadInternalNotesForCurrentUser'])->paginate(25);
    }

    /**
     * Batch-load invoice delivery status for the current page in one pass (zero N+1).
     *
     * @return array<int, ?array{state: string, label: string, short_date: ?string, sent_at_dhaka: ?string, sent_by: ?string, tone: string}>
     */
    public function getInvoiceStatusesForPage(LengthAwarePaginator $orders): array
    {
        if ($this->isFactoryManager()) {
            return [];
        }

        return InvoiceDeliveryStatus::forOrders(collect($orders->items()));
    }

    public function getEmptyChipMessage(): string
    {
        return match ($this->statusChip) {
            'active' => 'No active orders right now',
            'pending' => 'No orders waiting for approval',
            'correction' => 'No orders needing correction',
            'approved' => 'No approved orders waiting to be understood',
            'understood' => 'No orders currently marked Understood',
            'new_jobs' => 'No new factory jobs right now',
            'in_production' => 'No orders currently in production',
            'production_done', 'done' => 'No orders in production done',
            'polish' => 'No orders currently in polish',
            'ready' => 'No orders ready to deliver',
            'delivered' => 'No delivered orders yet',
            'servicing' => 'No orders in servicing',
            'deleted' => 'No deleted orders',
            'cancelled' => 'No cancelled orders',
            'overdue' => 'No overdue orders',
            default => 'No orders yet',
        };
    }

    public function shouldShowDeliveryGroups(): bool
    {
        return $this->sort === 'delivery_soonest'
            && trim($this->search) === ''
            && ! in_array($this->statusChip, ['overdue', 'delivered', 'cancelled', 'deleted'], true);
    }

    public function deliveryGroupLabel(Order $order): string
    {
        if (! $order->expected_delivery_date) {
            return 'No delivery date';
        }

        $today = ErpDate::nowDhaka()->startOfDay();
        $target = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();
        $days = (int) $today->diffInDays($target, false);

        if ($days < 0) {
            return 'Overdue';
        }
        if ($days === 0) {
            return 'Today';
        }
        if ($days === 1) {
            return 'Tomorrow';
        }
        if ($days <= 7) {
            return 'This week';
        }

        return 'Later';
    }

    /**
     * Compact delivery text for Line 3 of the 3-line row (text only, no second chip).
     *
     * @return array{text: string, tone: 'red'|'amber'|'grey'}|null
     */
    public function deliveryLineText(Order $order): ?array
    {
        if ($order->trashed()) {
            return null;
        }

        if ($order->internal_status === OrderStatus::Cancelled) {
            $dt = $order->cancelled_at ?? $order->updated_at;

            return [
                'text' => $dt ? 'Cancelled · '.ErpDate::toDhaka($dt)->format('j M') : 'Cancelled',
                'tone' => 'grey',
            ];
        }

        if ($order->internal_status === OrderStatus::Delivered || $order->delivered_at !== null) {
            $dt = $order->delivered_at ?? $order->expected_delivery_date;

            return [
                'text' => $dt ? 'Delivered · '.ErpDate::toDhaka($dt)->format('j M') : 'Delivered',
                'tone' => 'grey',
            ];
        }

        if (! $order->expected_delivery_date) {
            return null;
        }

        $today = ErpDate::nowDhaka()->startOfDay();
        $target = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();
        $days = (int) $today->diffInDays($target, false);
        $shortDate = $target->format('j M');

        if ($days < 0) {
            $late = abs($days);

            return [
                'text' => $late === 1 ? '1 day late' : "{$late} days late",
                'tone' => 'red',
            ];
        }

        if ($days === 0) {
            return [
                'text' => "Due today · {$shortDate}",
                'tone' => 'red',
            ];
        }

        if ($days === 1) {
            return [
                'text' => "Tomorrow · {$shortDate}",
                'tone' => 'amber',
            ];
        }

        if ($days <= 3) {
            return [
                'text' => "{$days} days left · {$shortDate}",
                'tone' => 'amber',
            ];
        }

        return [
            'text' => "{$days} days left · {$shortDate}",
            'tone' => 'grey',
        ];
    }

    public function modelsSummary(Order $order): string
    {
        $parts = [];
        foreach ($order->items as $item) {
            $code = trim((string) ($item->model_code_snapshot ?: $item->model_name_snapshot));
            $qty = (int) ($item->quantity ?? 1);
            if ($code !== '') {
                $parts[] = "{$code} ×{$qty}";
            }
        }

        if (count($parts) === 0) {
            return 'Custom order';
        }

        if (count($parts) > 2) {
            return implode(', ', array_slice($parts, 0, 2)).' +'.(count($parts) - 2).' more';
        }

        return implode(', ', $parts);
    }

    public function overdueDays(Order $order): int
    {
        return $order->overdueDaysCount();
    }

    public function relevantDateLabel(Order $order): string
    {
        if ($order->internal_status === OrderStatus::Delivered && $order->delivered_at) {
            return 'Delivered: '.ErpDate::toDhaka($order->delivered_at)->format('d M');
        }

        if ($order->internal_status === OrderStatus::Cancelled) {
            $dt = $order->cancelled_at ?? $order->updated_at;

            return $dt ? 'Cancelled: '.ErpDate::toDhaka($dt)->format('d M') : 'Cancelled';
        }

        if ($order->expected_delivery_date) {
            return 'Delivery: '.Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->format('d M');
        }

        return '';
    }

    public function desktopDeliveryDate(Order $order): string
    {
        if ($order->internal_status === OrderStatus::Delivered && $order->delivered_at) {
            return ErpDate::toDhaka($order->delivered_at)->format('d M Y');
        }

        if ($order->expected_delivery_date) {
            return Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->format('d M Y');
        }

        return 'Not set';
    }

    /**
     * Fixed status tone used consistently everywhere on the Orders page.
     */
    public function statusTone(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::PendingApproval => 'amber',
            OrderStatus::CorrectionNeeded => 'rose',
            OrderStatus::OrderApproved => 'blue',
            OrderStatus::InProduction => 'indigo',
            OrderStatus::ProductionDone => 'violet',
            OrderStatus::PolishRunning => 'sky',
            OrderStatus::ReadyToDelivery => 'teal',
            OrderStatus::Delivered => 'emerald',
            OrderStatus::ServicingRequired => 'orange',
            OrderStatus::Cancelled => 'stone',
        };
    }

    public function paymentTone(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::AllPaid => 'emerald',
            PaymentStatus::PartialPaid => 'amber',
            default => 'stone',
        };
    }

    public function formatMoney(float|int|string|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    protected function baseOrderQuery(): Builder
    {
        return OrderResource::getEloquentQuery();
    }
}
