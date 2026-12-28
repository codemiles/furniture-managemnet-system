<?php

namespace App\Services;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Customer;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\ServicingTicket;
use App\Models\ShowroomExpense;
use App\Models\User;
use App\Support\ErpDate;
use Illuminate\Support\Collection;

class AllInQueryService
{
    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly OrderTotalsService $totals,
    ) {}

    /**
     * Allowed query modes per role.
     * FactoryManager is excluded entirely; SalesManager cannot access company cash/balance modes.
     *
     * @return array<string, string>
     */
    public function allowedModesForUser(?User $user): array
    {
        if (! $user || $user->isRole(UserRole::FactoryManager)) {
            return [];
        }

        if ($user->isRole(UserRole::SalesManager)) {
            return [
                'product' => 'Product / Model Query',
                'customer' => 'Customer Query',
                'delivery' => 'Delivery & Status Query',
            ];
        }

        if ($user->isRole(UserRole::ShowroomManager) || $user->isAdminTier()) {
            return [
                'product' => 'Product / Model Query',
                'cash' => 'Cash & Collection Query',
                'customer' => 'Customer Query',
                'delivery' => 'Delivery & Status Query',
                'expense' => 'Expense & Net Cash Query',
            ];
        }

        return [];
    }

    public function normalizeMode(?User $user, ?string $mode): string
    {
        $allowed = $this->allowedModesForUser($user);

        if ($mode && array_key_exists($mode, $allowed)) {
            return $mode;
        }

        return array_key_first($allowed) ?? 'product';
    }

    /**
     * Product / Model summary: counts by lifecycle stage + model-specific money collected & due.
     *
     * @return array<string, mixed>
     */
    public function queryProductSummary(
        User $user,
        ?int $productId = null,
        ?string $category = null,
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        if (! array_key_exists('product', $this->allowedModesForUser($user))) {
            abort(403);
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $range = $this->analytics->resolveDateRange($preset, $customFrom, $customTo);

        $selectedProduct = $productId ? ProductCatalog::query()->find($productId) : null;

        $ordersQuery = Order::query()
            ->with(['customer', 'items.product', 'paymentTransactions'])
            ->whereNull('orders.deleted_at')
            ->whereBetween('orders.created_at', [$range['start_utc'], $range['end_utc']])
            ->when($this->isScopedToOwnOrders($user), fn ($q) => $q->where('orders.sales_manager_id', $user->id))
            ->when($productId || filled($category), function ($q) use ($productId, $category): void {
                $q->whereHas('items', function ($iq) use ($productId, $category): void {
                    if ($productId) {
                        $iq->where('product_id', $productId);
                    }
                    if (filled($category)) {
                        $iq->whereHas('product', fn ($p) => $p->where('category', $category));
                    }
                });
            })
            ->orderByDesc('orders.id');

        $totalOrders = 0;
        $totalQty = 0;
        $pendingOrders = 0;
        $pendingQty = 0;
        $inProductionOrders = 0;
        $inProductionQty = 0;
        $readyOrders = 0;
        $readyQty = 0;
        $deliveredOrders = 0;
        $deliveredQty = 0;
        $cancelledOrders = 0;
        $cancelledQty = 0;

        $orderTotal = '0.00';
        $modelSalesValue = '0.00';
        $modelCollected = '0.00';
        $modelDue = '0.00';

        $rows = [];
        $totalMatchedRows = 0;

        $ordersQuery->chunk(250, function ($orders) use (
            $productId,
            $category,
            $offset,
            $perPage,
            &$totalOrders,
            &$totalQty,
            &$pendingOrders,
            &$pendingQty,
            &$inProductionOrders,
            &$inProductionQty,
            &$readyOrders,
            &$readyQty,
            &$deliveredOrders,
            &$deliveredQty,
            &$cancelledOrders,
            &$cancelledQty,
            &$orderTotal,
            &$modelSalesValue,
            &$modelCollected,
            &$modelDue,
            &$rows,
            &$totalMatchedRows,
        ): void {
            foreach ($orders as $order) {
                $matchingItems = $order->items->filter(function ($item) use ($productId, $category): bool {
                    if ($productId && (int) $item->product_id !== $productId) {
                        return false;
                    }
                    if (filled($category) && $item->product?->category !== $category) {
                        return false;
                    }

                    return true;
                });

                if (($productId || filled($category)) && $matchingItems->isEmpty()) {
                    continue;
                }

                $itemQty = (int) $matchingItems->sum('quantity');
                $modelLineTotal = $this->sumMoney($matchingItems->pluck('line_total'));
                $orderSubTotal = $this->normalizeMoney((string) $order->sub_total);

                if ($order->internal_status === OrderStatus::Cancelled) {
                    $cancelledOrders++;
                    $cancelledQty += $itemQty;
                } else {
                    $totalOrders++;
                    $totalQty += $itemQty;

                    if (in_array($order->internal_status, [OrderStatus::PendingApproval, OrderStatus::CorrectionNeeded], true)) {
                        $pendingOrders++;
                        $pendingQty += $itemQty;
                    } elseif (in_array($order->internal_status, [
                        OrderStatus::OrderApproved,
                        OrderStatus::InProduction,
                        OrderStatus::ProductionDone,
                        OrderStatus::PolishRunning,
                    ], true)) {
                        $inProductionOrders++;
                        $inProductionQty += $itemQty;
                    } elseif ($order->internal_status === OrderStatus::ReadyToDelivery) {
                        $readyOrders++;
                        $readyQty += $itemQty;
                    } elseif (in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::ServicingRequired], true)) {
                        $deliveredOrders++;
                        $deliveredQty += $itemQty;
                    }
                }

                // Compute canonical reconciled order totals via OrderTotalsService.
                $orderTotals = $this->totals->forOrder($order);
                $isMultiModelOrder = ($productId || filled($category)) && ($order->items->count() > $matchingItems->count());

                $shareRatio = (! $isMultiModelOrder || bccomp($orderSubTotal, '0.00', 2) <= 0)
                    ? '1.000000'
                    : bcdiv($modelLineTotal, $orderSubTotal, 6);

                if (! $orderTotals['counted']) {
                    $rowOrderTotal = '0.00';
                    $rowSales = '0.00';
                    $rowCollected = '0.00';
                    $rowDue = '0.00';
                } elseif (! $isMultiModelOrder) {
                    // Full order belongs to this scope: exact grand_total, verified collected, and reconciled due.
                    $rowOrderTotal = $orderTotals['order_total'];
                    $rowSales = $modelLineTotal;
                    $rowCollected = $orderTotals['collected'];
                    $rowDue = $orderTotals['due'];
                } else {
                    // Multi-model order filtered to one model: proportional share that still reconciles.
                    $rowOrderTotal = bcmul($orderTotals['order_total'], $shareRatio, 2);
                    $rowSales = $modelLineTotal;
                    $rowCollected = bcmul($orderTotals['collected'], $shareRatio, 2);
                    $rowDue = bcsub($rowOrderTotal, $rowCollected, 2);
                }

                if ($orderTotals['counted']) {
                    $orderTotal = bcadd($orderTotal, $rowOrderTotal, 2);
                    $modelSalesValue = bcadd($modelSalesValue, $rowSales, 2);
                    $modelCollected = bcadd($modelCollected, $rowCollected, 2);
                    $modelDue = bcadd($modelDue, $rowDue, 2);
                }

                if ($totalMatchedRows >= $offset && $totalMatchedRows < ($offset + $perPage)) {
                    $rows[] = [
                        'order_id' => $order->id,
                        'invoice_no' => $order->invoice_no,
                        'url' => OrderResource::getUrl('view', ['record' => $order]),
                        'customer_name' => $order->customer?->full_name ?? '—',
                        'customer_phone' => $order->customer?->primary_phone ?? '—',
                        'model_codes' => $matchingItems->pluck('model_code_snapshot')->unique()->implode(', '),
                        'qty' => $itemQty,
                        'model_value' => $modelLineTotal,
                        'grand_total' => $this->normalizeMoney((string) $order->grand_total),
                        'collected' => $rowCollected,
                        'due' => $rowDue,
                        'status' => $order->displayStatusLabel(),
                        'status_value' => $order->internal_status->value,
                        'created_dhaka' => ErpDate::toDhaka($order->created_at)->format('d M Y'),
                        'delivery_date' => $order->expected_delivery_date?->format('d M Y') ?? '—',
                        'is_multi_model' => $isMultiModelOrder,
                    ];
                }
                $totalMatchedRows++;
            }
        });

        $cancelledAdvanceHeld = (! $productId && ! filled($category))
            ? $this->totals->cancelledAdvanceHeld($range, $this->isScopedToOwnOrders($user) ? $user->id : null)
            : '0.00';

        return [
            'mode' => 'product',
            'range' => $range,
            'selected_product' => $selectedProduct ? [
                'id' => $selectedProduct->id,
                'model_code' => $selectedProduct->model_code,
                'model_name' => $selectedProduct->model_name,
                'category' => $selectedProduct->category,
                'standard_price' => $this->normalizeMoney((string) $selectedProduct->standard_price),
            ] : null,
            'category' => $category,
            'summary' => [
                'total_orders' => $totalOrders,
                'total_qty' => $totalQty,
                'pending_orders' => $pendingOrders,
                'pending_qty' => $pendingQty,
                'in_production_orders' => $inProductionOrders,
                'in_production_qty' => $inProductionQty,
                'ready_orders' => $readyOrders,
                'ready_qty' => $readyQty,
                'delivered_orders' => $deliveredOrders,
                'delivered_qty' => $deliveredQty,
                'cancelled_orders' => $cancelledOrders,
                'cancelled_qty' => $cancelledQty,
                'order_total' => $orderTotal,
                'model_sales_value' => $modelSalesValue,
                'model_collected' => $modelCollected,
                'model_due' => $modelDue,
                'collected_pct' => $this->totals->collectedPercent($modelCollected, $orderTotal),
                'cancelled_advance_held' => $cancelledAdvanceHeld,
            ],
            'rows' => $rows,
            'pagination' => $this->paginationMeta($page, $perPage, $totalMatchedRows),
        ];
    }

    /**
     * Cash & Payment Collection summary (SuperAdmin & ShowroomManager only).
     *
     * @return array<string, mixed>
     */
    public function queryCashCollection(
        User $user,
        ?string $paymentMethod = null,
        ?string $transactionType = null,
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        if (! array_key_exists('cash', $this->allowedModesForUser($user))) {
            abort(403);
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $range = $this->analytics->resolveDateRange($preset, $customFrom, $customTo);

        $baseQuery = PaymentTransaction::query()
            ->with(['order.customer', 'collectedBy'])
            ->whereHas('order', function ($o) use ($range): void {
                $o->whereNull('deleted_at')
                    ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']]);
            })
            ->where(function ($q): void {
                $q->where('transaction_type', TransactionType::DueCollection->value)
                    ->orWhere('transaction_type', TransactionType::Refund->value)
                    ->orWhere(function ($adv): void {
                        $adv->where('transaction_type', TransactionType::Advance->value)
                            ->whereHas('order', fn ($o) => $o->whereNull('deleted_at')
                                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                                ->where('is_payment_verified', true));
                    });
            });

        if (filled($paymentMethod)) {
            $baseQuery->where('payment_method', $paymentMethod);
        }

        if (filled($transactionType)) {
            $baseQuery->where('transaction_type', $transactionType);
        }

        $totalCollected = '0.00';
        $advanceTotal = '0.00';
        $dueTotal = '0.00';
        $channels = [];

        foreach (PaymentMethod::cases() as $method) {
            $channels[$method->value] = '0.00';
        }

        $rows = [];
        $transactionCount = 0;

        $baseQuery->orderByDesc('paid_at')->chunk(250, function ($transactions) use (
            $offset,
            $perPage,
            &$totalCollected,
            &$advanceTotal,
            &$dueTotal,
            &$channels,
            &$rows,
            &$transactionCount,
        ): void {
            foreach ($transactions as $trx) {
                $rawAmt = $this->normalizeMoney((string) $trx->amount);
                $signedAmt = $trx->transaction_type === TransactionType::Refund
                    ? '-'.ltrim($rawAmt, '-')
                    : $rawAmt;

                $totalCollected = bcadd($totalCollected, $signedAmt, 2);

                if ($trx->transaction_type === TransactionType::Advance) {
                    $advanceTotal = bcadd($advanceTotal, $rawAmt, 2);
                } elseif ($trx->transaction_type === TransactionType::DueCollection) {
                    $dueTotal = bcadd($dueTotal, $rawAmt, 2);
                }

                $methodVal = $trx->payment_method?->value;
                if ($methodVal && isset($channels[$methodVal])) {
                    $channels[$methodVal] = bcadd($channels[$methodVal], $signedAmt, 2);
                }

                if ($transactionCount >= $offset && $transactionCount < ($offset + $perPage)) {
                    $rows[] = [
                        'id' => $trx->id,
                        'paid_at_dhaka' => ErpDate::toDhaka($trx->paid_at)->format('d M Y, h:i A'),
                        'invoice_no' => $trx->order?->invoice_no ?? '—',
                        'url' => $trx->order ? OrderResource::getUrl('view', ['record' => $trx->order]) : null,
                        'customer_name' => $trx->order?->customer?->full_name ?? '—',
                        'transaction_type' => $trx->transaction_type?->label() ?? '—',
                        'payment_method' => $trx->payment_method?->label() ?? '—',
                        'reference_note' => $trx->reference_note ?: '—',
                        'amount' => $signedAmt,
                        'recorded_by' => $trx->collectedBy?->name ?? '—',
                    ];
                }
                $transactionCount++;
            }
        });

        return [
            'mode' => 'cash',
            'range' => $range,
            'summary' => [
                'total_collected' => $totalCollected,
                'advance_total' => $advanceTotal,
                'due_total' => $dueTotal,
                'cancelled_advance_held' => $this->totals->cancelledAdvanceHeld($range),
                'transaction_count' => $transactionCount,
                'channels' => $channels,
            ],
            'rows' => $rows,
            'pagination' => $this->paginationMeta($page, $perPage, $transactionCount),
        ];
    }

    /**
     * Customer order history query.
     *
     * @return array<string, mixed>
     */
    public function queryCustomerSummary(
        User $user,
        ?int $customerId = null,
        string $preset = 'all_time',
        ?string $customFrom = null,
        ?string $customTo = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        if (! array_key_exists('customer', $this->allowedModesForUser($user))) {
            abort(403);
        }

        $range = $this->analytics->resolveDateRange($preset, $customFrom, $customTo);
        $customer = $customerId ? Customer::query()->find($customerId) : null;

        if ($customer && $this->isScopedToOwnOrders($user)) {
            $canSeeCustomer = (int) $customer->created_by_id === (int) $user->id
                || Order::query()
                    ->where('customer_id', $customer->id)
                    ->where('sales_manager_id', $user->id)
                    ->exists();

            if (! $canSeeCustomer) {
                $customer = null;
            }
        }

        if (! $customer) {
            return [
                'mode' => 'customer',
                'range' => $range,
                'customer' => null,
                'summary' => [
                    'total_orders' => 0,
                    'delivered_orders' => 0,
                    'active_orders' => 0,
                    'cancelled_orders' => 0,
                    'total_billed' => '0.00',
                    'total_paid' => '0.00',
                    'total_due' => '0.00',
                ],
                'rows' => [],
            ];
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $ordersQuery = Order::query()
            ->with(['items', 'paymentTransactions'])
            ->where('customer_id', $customer->id)
            ->when($this->isScopedToOwnOrders($user), fn ($q) => $q->where('sales_manager_id', $user->id))
            ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
            ->orderByDesc('id');

        $totalOrders = 0;
        $deliveredOrders = 0;
        $activeOrders = 0;
        $cancelledOrders = 0;
        $totalBilled = '0.00';
        $totalPaid = '0.00';
        $totalDue = '0.00';
        $rows = [];
        $totalMatchedRows = 0;

        $ordersQuery->chunk(250, function ($orders) use (
            $offset,
            $perPage,
            &$totalOrders,
            &$deliveredOrders,
            &$activeOrders,
            &$cancelledOrders,
            &$totalBilled,
            &$totalPaid,
            &$totalDue,
            &$rows,
            &$totalMatchedRows,
        ): void {
            foreach ($orders as $order) {
                $t = $this->totals->forOrder($order);
                $grand = $t['order_total'];
                $verifiedPaid = $t['collected'];
                $due = $t['due'];

                if (! $t['counted']) {
                    $cancelledOrders++;
                } else {
                    $totalOrders++;
                    if ($order->internal_status === OrderStatus::Delivered) {
                        $deliveredOrders++;
                    } else {
                        $activeOrders++;
                    }
                    $totalBilled = bcadd($totalBilled, $grand, 2);
                    $totalPaid = bcadd($totalPaid, $verifiedPaid, 2);
                    $totalDue = bcadd($totalDue, $due, 2);
                }

                if ($totalMatchedRows >= $offset && $totalMatchedRows < ($offset + $perPage)) {
                    $rows[] = [
                        'order_id' => $order->id,
                        'invoice_no' => $order->invoice_no,
                        'url' => OrderResource::getUrl('view', ['record' => $order]),
                        'models' => $order->items->map(fn ($i) => "{$i->model_code_snapshot}".($i->quantity > 1 ? " ×{$i->quantity}" : ''))->implode(', '),
                        'grand_total' => $grand,
                        'paid' => $verifiedPaid,
                        'due' => $due,
                        'status' => $order->displayStatusLabel(),
                        'status_value' => $order->internal_status->value,
                        'delivery_date' => $order->expected_delivery_date?->format('d M Y') ?? '—',
                    ];
                }
                $totalMatchedRows++;
            }
        });

        return [
            'mode' => 'customer',
            'range' => $range,
            'customer' => [
                'id' => $customer->id,
                'customer_code' => $customer->customer_code,
                'full_name' => $customer->full_name,
                'primary_phone' => $customer->primary_phone,
                'alt_phone' => $customer->alt_phone,
            ],
            'summary' => [
                'total_orders' => $totalOrders,
                'delivered_orders' => $deliveredOrders,
                'active_orders' => $activeOrders,
                'cancelled_orders' => $cancelledOrders,
                'total_billed' => $totalBilled,
                'total_paid' => $totalPaid,
                'total_due' => $totalDue,
            ],
            'rows' => $rows,
            'pagination' => $this->paginationMeta($page, $perPage, $totalMatchedRows),
        ];
    }

    /**
     * Delivery & Status Schedule Query.
     *
     * @return array<string, mixed>
     */
    public function queryDeliverySchedule(
        User $user,
        ?string $status = null,
        ?string $source = null,
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        if (! array_key_exists('delivery', $this->allowedModesForUser($user))) {
            abort(403);
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $range = $this->analytics->resolveDateRange($preset, $customFrom, $customTo);
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        $query = Order::query()
            ->with(['customer', 'items', 'paymentTransactions'])
            ->whereNull('orders.deleted_at')
            ->when($this->isScopedToOwnOrders($user), fn ($q) => $q->where('sales_manager_id', $user->id))
            ->whereBetween('expected_delivery_date', [$range['from_dhaka'], $range['to_dhaka']]);

        if ($status === 'overdue') {
            $query->whereNotNull('approved_at')
                ->whereNull('delivered_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereDate('expected_delivery_date', '<', $todayDhaka);
        } elseif (filled($status)) {
            $query->where('internal_status', $status);
        }

        if (filled($source)) {
            $query->where('fulfillment_source', $source);
        }

        $factoryCount = 0;
        $showroomCount = 0;
        $pendingDueOnDelivery = '0.00';
        $deliveredCount = 0;
        $rows = [];
        $matchingOrders = 0;

        $query->orderBy('expected_delivery_date')->chunk(250, function ($orders) use (
            $offset,
            $perPage,
            $todayDhaka,
            &$factoryCount,
            &$showroomCount,
            &$pendingDueOnDelivery,
            &$deliveredCount,
            &$rows,
            &$matchingOrders,
        ): void {
            foreach ($orders as $order) {
                if ($order->fulfillment_source === FulfillmentSource::Factory) {
                    $factoryCount++;
                } else {
                    $showroomCount++;
                }

                $orderTotals = $this->totals->forOrder($order);
                if ($order->internal_status === OrderStatus::Delivered) {
                    $deliveredCount++;
                } elseif ($orderTotals['counted']) {
                    $pendingDueOnDelivery = bcadd($pendingDueOnDelivery, $orderTotals['due'], 2);
                }

                if ($matchingOrders >= $offset && $matchingOrders < ($offset + $perPage)) {
                    $rows[] = [
                        'order_id' => $order->id,
                        'invoice_no' => $order->invoice_no,
                        'url' => OrderResource::getUrl('view', ['record' => $order]),
                        'customer_name' => $order->customer?->full_name ?? '—',
                        'customer_phone' => $order->customer?->primary_phone ?? '—',
                        'models' => $order->items->map(fn ($i) => "{$i->model_code_snapshot}".($i->quantity > 1 ? " ×{$i->quantity}" : ''))->implode(', '),
                        'source' => $order->fulfillment_source->label(),
                        'status' => $order->displayStatusLabel(),
                        'status_value' => $order->internal_status->value,
                        'delivery_date' => $order->expected_delivery_date?->format('d M Y') ?? '—',
                        'due' => $orderTotals['due'],
                        'is_overdue' => $order->approved_at !== null
                            && $order->delivered_at === null
                            && $order->internal_status !== OrderStatus::Cancelled
                            && $order->expected_delivery_date?->toDateString() < $todayDhaka,
                    ];
                }
                $matchingOrders++;
            }
        });

        return [
            'mode' => 'delivery',
            'range' => $range,
            'summary' => [
                'matching_orders' => $matchingOrders,
                'factory_count' => $factoryCount,
                'showroom_count' => $showroomCount,
                'delivered_count' => $deliveredCount,
                'pending_due_on_delivery' => $pendingDueOnDelivery,
            ],
            'rows' => $rows,
            'pagination' => $this->paginationMeta($page, $perPage, $matchingOrders),
        ];
    }

    /**
     * Expense & Net Cash Flow summary (SuperAdmin & ShowroomManager only).
     *
     * @return array<string, mixed>
     */
    public function queryExpenseSummary(
        User $user,
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
    ): array {
        if (! array_key_exists('expense', $this->allowedModesForUser($user))) {
            abort(403);
        }

        $kpis = $this->analytics->getKpis($preset, $customFrom, $customTo);
        $range = $kpis['range'];

        $collected = $this->normalizeMoney((string) $kpis['total_money_collected']);
        $expenses = $this->normalizeMoney((string) $kpis['recorded_expenses']);
        $netCash = bcsub($collected, $expenses, 2);

        $pettyCashItems = ShowroomExpense::query()
            ->with('showroomManager')
            ->whereBetween('expense_date', [$range['from_dhaka'], $range['to_dhaka']])
            ->orderByDesc('expense_date')
            ->limit(25)
            ->get()
            ->map(fn (ShowroomExpense $e): array => [
                'date' => $e->expense_date?->format('d M Y') ?? '—',
                'category' => 'Petty Cash: '.($e->expense_head ?: 'General'),
                'note' => $e->notes ?: '—',
                'amount' => $this->normalizeMoney((string) $e->amount),
                'by' => $e->showroomManager?->name ?? '—',
            ]);

        $servicingItems = ServicingTicket::query()
            ->with(['order'])
            ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
            ->where('servicing_cost', '>', 0)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (ServicingTicket $s): array => [
                'date' => ErpDate::toDhaka($s->created_at)->format('d M Y'),
                'category' => 'Servicing ('.($s->order?->invoice_no ?? 'Ticket').')',
                'note' => $s->issue_details ?: '—',
                'amount' => $this->normalizeMoney((string) $s->servicing_cost),
                'by' => 'Showroom',
            ]);

        $khataItems = KhataLog::query()
            ->with('factoryManager')
            ->whereNotNull('total_amount')
            ->whereBetween('entry_date', [$range['from_dhaka'], $range['to_dhaka']])
            ->orderByDesc('entry_date')
            ->limit(25)
            ->get()
            ->map(fn (KhataLog $k): array => [
                'date' => $k->entry_date?->format('d M Y') ?? '—',
                'category' => 'Factory Khata #'.$k->id.($k->category ? " ({$k->category})" : ''),
                'note' => $k->short_note ?: 'Khata log entry',
                'amount' => $this->normalizeMoney((string) $k->total_amount),
                'by' => $k->factoryManager?->name ?? '—',
            ]);

        $rows = $pettyCashItems
            ->concat($servicingItems)
            ->concat($khataItems)
            ->values()
            ->all();

        return [
            'mode' => 'expense',
            'range' => $range,
            'summary' => [
                'total_collected' => $collected,
                'petty_cash' => $this->normalizeMoney((string) $kpis['expense_breakdown']['petty_cash']),
                'servicing' => $this->normalizeMoney((string) $kpis['expense_breakdown']['servicing']),
                'khata' => $this->normalizeMoney((string) $kpis['expense_breakdown']['khata']),
                'total_expenses' => $expenses,
                'net_cash' => $netCash,
            ],
            'rows' => $rows,
        ];
    }

    private function isScopedToOwnOrders(User $user): bool
    {
        return $user->isRole(UserRole::SalesManager);
    }

    private function verifiedOrderPaidAmount(Order $order): string
    {
        return $this->totals->verifiedCollectedForOrder($order);
    }

    private function sumMoney(Collection $amounts): string
    {
        $total = '0.00';
        foreach ($amounts as $amt) {
            $total = bcadd($total, $this->normalizeMoney((string) $amt), 2);
        }

        return $total;
    }

    /**
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    private function paginationMeta(int $page, int $perPage, int $total): array
    {
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));

        return [
            'page' => min($page, $lastPage),
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ];
    }

    private function normalizeMoney(?string $value): string
    {
        $num = is_numeric($value) ? (float) $value : 0.0;

        return number_format($num, 2, '.', '');
    }
}
