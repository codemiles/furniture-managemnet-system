<?php

namespace App\Filament\Resources\OrderResource\Pages;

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

    #[Url(except: 'newest')]
    public string $sort = 'newest';

    #[Url(as: 'activeTab', except: 'all')]
    public string $statusChip = 'all';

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
        $this->statusChip = $chip !== '' ? $chip : 'all';
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['newest', 'delivery_soonest', 'highest_due', 'oldest'];
        if (! $this->canSeeMoney() && $sort === 'highest_due') {
            $sort = 'newest';
        }
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'newest';
        $this->resetPage();
    }

    public function applySheetFilters(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusChip = 'all';
        $this->paymentFilter = '';
        $this->sourceFilter = '';
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->salespersonFilter = '';
        $this->sort = 'newest';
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
            'delivery_soonest' => 'Delivery soonest',
            'highest_due' => 'Highest due',
            'oldest' => 'Oldest',
            default => 'Newest',
        };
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
                ['key' => 'all', 'label' => 'All', 'count' => $allCount, 'always_show' => true],
                ['key' => 'approved', 'label' => 'Order Approved', 'count' => $approvedNotUnderstood, 'always_show' => true],
                ['key' => 'understood', 'label' => 'Understood', 'count' => $understoodCount, 'always_show' => true],
                ['key' => 'in_production', 'label' => 'Production Started', 'count' => (int) ($statusCounts[OrderStatus::InProduction->value] ?? 0), 'always_show' => true],
                ['key' => 'production_done', 'label' => 'Production Done', 'count' => (int) ($statusCounts[OrderStatus::ProductionDone->value] ?? 0), 'always_show' => true],
                ['key' => 'polish', 'label' => 'Polish Running', 'count' => (int) ($statusCounts[OrderStatus::PolishRunning->value] ?? 0), 'always_show' => true],
                ['key' => 'ready', 'label' => 'Ready to Deliver', 'count' => (int) ($statusCounts[OrderStatus::ReadyToDelivery->value] ?? 0), 'always_show' => true],
                ['key' => 'delivered', 'label' => 'Delivered', 'count' => (int) ($statusCounts[OrderStatus::Delivered->value] ?? 0), 'always_show' => true],
                ['key' => 'servicing', 'label' => 'Servicing', 'count' => (int) ($statusCounts[OrderStatus::ServicingRequired->value] ?? 0), 'always_show' => false],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => (int) ($statusCounts[OrderStatus::Cancelled->value] ?? 0), 'always_show' => false],
            ];
        } else {
            $overdueCount = (clone $base)
                ->whereIn('internal_status', [
                    OrderStatus::OrderApproved->value,
                    OrderStatus::InProduction->value,
                    OrderStatus::ProductionDone->value,
                    OrderStatus::PolishRunning->value,
                    OrderStatus::ReadyToDelivery->value,
                ])
                ->whereDate('expected_delivery_date', '<', $todayDhaka)
                ->count();

            $invPart = InvoiceDeliveryStatus::partitionOrderIds($base);

            $candidates = [
                ['key' => 'all', 'label' => 'All', 'count' => $allCount, 'always_show' => true],
                ['key' => 'invoice_not_sent', 'label' => 'Invoice not sent', 'count' => count($invPart['not_sent_ids']), 'always_show' => true],
                ['key' => 'invoice_sent', 'label' => 'Invoice sent', 'count' => count($invPart['sent_ids']), 'always_show' => true],
                ['key' => 'pending', 'label' => 'Pending Approval', 'count' => (int) ($statusCounts[OrderStatus::PendingApproval->value] ?? 0), 'always_show' => true],
                ['key' => 'correction', 'label' => 'Correction Needed', 'count' => (int) ($statusCounts[OrderStatus::CorrectionNeeded->value] ?? 0), 'always_show' => false],
                ['key' => 'approved', 'label' => 'Order Approved', 'count' => $approvedNotUnderstood, 'always_show' => true],
                ['key' => 'understood', 'label' => 'Understood', 'count' => $understoodCount, 'always_show' => true],
                ['key' => 'in_production', 'label' => 'Production Started', 'count' => (int) ($statusCounts[OrderStatus::InProduction->value] ?? 0), 'always_show' => true],
                ['key' => 'production_done', 'label' => 'Production Done', 'count' => (int) ($statusCounts[OrderStatus::ProductionDone->value] ?? 0), 'always_show' => true],
                ['key' => 'polish', 'label' => 'Polish Running', 'count' => (int) ($statusCounts[OrderStatus::PolishRunning->value] ?? 0), 'always_show' => true],
                ['key' => 'ready', 'label' => 'Ready to Deliver', 'count' => (int) ($statusCounts[OrderStatus::ReadyToDelivery->value] ?? 0), 'always_show' => true],
                ['key' => 'delivered', 'label' => 'Delivered', 'count' => (int) ($statusCounts[OrderStatus::Delivered->value] ?? 0), 'always_show' => true],
                ['key' => 'servicing', 'label' => 'Servicing', 'count' => (int) ($statusCounts[OrderStatus::ServicingRequired->value] ?? 0), 'always_show' => false],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => (int) ($statusCounts[OrderStatus::Cancelled->value] ?? 0), 'always_show' => false],
                ['key' => 'overdue', 'label' => 'Overdue', 'count' => $overdueCount, 'always_show' => false],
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

        // Status chip filter (unified across all roles, including legacy Factory aliases)
        match ($this->statusChip) {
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
            'overdue' => $query->whereIn('internal_status', [
                OrderStatus::OrderApproved->value,
                OrderStatus::InProduction->value,
                OrderStatus::ProductionDone->value,
                OrderStatus::PolishRunning->value,
                OrderStatus::ReadyToDelivery->value,
            ])->whereDate('expected_delivery_date', '<', $todayDhaka),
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
        $search = trim($this->search);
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

        $effectiveSort = (! $this->canSeeMoney() && $this->sort === 'highest_due') ? 'newest' : $this->sort;

        match ($effectiveSort) {
            'delivery_soonest' => $query->orderByRaw('expected_delivery_date IS NULL ASC')->orderBy('expected_delivery_date')->orderByDesc('id'),
            'highest_due' => $query->orderByDesc('due_amount')->orderByDesc('id'),
            'oldest' => $query->orderByRaw('COALESCE(approved_at, created_at) ASC')->orderBy('id'),
            default => $query->orderByRaw('COALESCE(approved_at, created_at) DESC')->orderByDesc('id'),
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
        if (! $order->expected_delivery_date) {
            return 0;
        }

        if (! in_array($order->internal_status, [
            OrderStatus::OrderApproved,
            OrderStatus::InProduction,
            OrderStatus::ProductionDone,
            OrderStatus::PolishRunning,
            OrderStatus::ReadyToDelivery,
        ], true)) {
            return 0;
        }

        $todayDhaka = ErpDate::nowDhaka()->startOfDay();
        $expected = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();

        return $expected->lt($todayDhaka) ? (int) $expected->diffInDays($todayDhaka) : 0;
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
