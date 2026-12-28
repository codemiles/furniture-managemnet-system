<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Models\Order;
use App\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for all ERP order money totals and active order scoping.
 *
 * Canonical definitions (Batch P):
 * - Active order: NOT cancelled (internal_status != 'cancelled') and NOT soft-deleted (deleted_at IS NULL).
 *   Pending approval and correction-needed orders ARE included as active orders everywhere.
 * - Order Total: grand_total = sub_total + mattress_price - discount + delivery_charge.
 * - Collected: verified Advance + DueCollection - Refund, for active orders only.
 *   Unverified advances (orders.is_payment_verified = false) are NOT counted in Collected.
 * - Due: Order Total - Collected (always reconciles for the same set of orders).
 * - % Collected: Collected / Order Total * 100.
 * - Cancelled advance held: verified Advance - Refund on non-deleted cancelled orders only.
 * - Deleted orders: excluded everywhere (including cancelled advance held, counts, charts, reports).
 */
class OrderTotalsService
{
    /**
     * Base Eloquent query for active (non-deleted, non-cancelled) orders.
     *
     * @param  array{start_utc: mixed, end_utc: mixed}|null  $range  Optional created_at UTC bounds.
     */
    public function activeOrdersQuery(?array $range = null, ?int $salesManagerId = null, ?int $customerId = null): Builder
    {
        $query = Order::query()
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value);

        if ($range !== null && isset($range['start_utc'], $range['end_utc'])) {
            $query->whereBetween('orders.created_at', [$range['start_utc'], $range['end_utc']]);
        }

        if ($salesManagerId !== null) {
            $query->where('orders.sales_manager_id', $salesManagerId);
        }

        if ($customerId !== null) {
            $query->where('orders.customer_id', $customerId);
        }

        return $query;
    }

    /**
     * Compute reconciled totals for any active-orders query without join duplication.
     *
     * @return array{
     *     order_count: int,
     *     order_total: string,
     *     items_total: string,
     *     collected: string,
     *     due: string,
     *     collected_pct: ?float,
     *     channels: array<string, string>
     * }
     */
    public function summarizeOrdersQuery(Builder $ordersQuery): array
    {
        $base = (clone $ordersQuery)
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value);

        $agg = (clone $base)
            ->reorder()
            ->selectRaw('COUNT(orders.id) as order_count, COALESCE(SUM(orders.grand_total), 0) as order_total, COALESCE(SUM(orders.sub_total), 0) as items_total')
            ->first();

        $orderCount = (int) ($agg?->order_count ?? 0);
        $orderTotal = $this->normalizeMoney($agg?->order_total);
        $itemsTotal = $this->normalizeMoney($agg?->items_total);

        $orderIdsSubquery = (clone $base)->reorder()->select('orders.id');

        $channelRows = PaymentTransaction::query()
            ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
            ->whereIn('payment_transactions.order_id', $orderIdsSubquery)
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
            ->where(function ($q): void {
                $q->where('payment_transactions.transaction_type', TransactionType::DueCollection->value)
                    ->orWhere('payment_transactions.transaction_type', TransactionType::Refund->value)
                    ->orWhere(function ($adv): void {
                        $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                            ->where('orders.is_payment_verified', true);
                    });
            })
            ->select(
                'payment_transactions.payment_method',
                DB::raw("COALESCE(SUM(CASE WHEN payment_transactions.transaction_type = '".TransactionType::Refund->value."' THEN -ABS(payment_transactions.amount) ELSE payment_transactions.amount END), 0) as net_total")
            )
            ->groupBy('payment_transactions.payment_method')
            ->pluck('net_total', 'payment_transactions.payment_method')
            ->all();

        $channels = [];
        $collected = '0.00';
        foreach (PaymentMethod::cases() as $method) {
            $amt = $this->normalizeMoney($channelRows[$method->value] ?? '0.00');
            $channels[$method->value] = $amt;
            $collected = bcadd($collected, $amt, 2);
        }

        // Include any payment method outside the enum if present in DB (defensive)
        foreach ($channelRows as $methodKey => $val) {
            if (! array_key_exists($methodKey, $channels)) {
                $collected = bcadd($collected, $this->normalizeMoney($val), 2);
            }
        }

        $due = bcsub($orderTotal, $collected, 2);

        return [
            'order_count' => $orderCount,
            'order_total' => $orderTotal,
            'items_total' => $itemsTotal,
            'collected' => $collected,
            'due' => $due,
            'collected_pct' => $this->collectedPercent($collected, $orderTotal),
            'channels' => $channels,
        ];
    }

    /**
     * Convenience wrapper: summarize active orders for a date range and optional scope.
     *
     * @param  array{start_utc: mixed, end_utc: mixed}|null  $range
     */
    public function summarize(?array $range = null, ?int $salesManagerId = null, ?int $customerId = null): array
    {
        return $this->summarizeOrdersQuery($this->activeOrdersQuery($range, $salesManagerId, $customerId));
    }

    /**
     * Verified advance held (minus refunds) on non-deleted cancelled orders.
     * Deleted orders are strictly excluded.
     *
     * @param  array{start_utc: mixed, end_utc: mixed}|null  $range
     */
    public function cancelledAdvanceHeld(?array $range = null, ?int $salesManagerId = null, ?int $customerId = null): string
    {
        $cancelledOrders = Order::query()
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', OrderStatus::Cancelled->value)
            ->when(
                $range !== null && isset($range['start_utc'], $range['end_utc']),
                fn (Builder $q) => $q->whereBetween('orders.created_at', [$range['start_utc'], $range['end_utc']])
            )
            ->when($salesManagerId !== null, fn (Builder $q) => $q->where('orders.sales_manager_id', $salesManagerId))
            ->when($customerId !== null, fn (Builder $q) => $q->where('orders.customer_id', $customerId))
            ->select('orders.id');

        $net = PaymentTransaction::query()
            ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
            ->whereIn('payment_transactions.order_id', $cancelledOrders)
            ->whereNull('orders.deleted_at')
            ->where('orders.internal_status', OrderStatus::Cancelled->value)
            ->where(function ($q): void {
                $q->where('payment_transactions.transaction_type', TransactionType::Refund->value)
                    ->orWhere(function ($adv): void {
                        $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                            ->where('orders.is_payment_verified', true);
                    });
            })
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_transactions.transaction_type = '".TransactionType::Refund->value."' THEN -ABS(payment_transactions.amount) ELSE payment_transactions.amount END), 0) as total")
            ->value('total');

        $normalized = $this->normalizeMoney($net);

        return bccomp($normalized, '0.00', 2) < 0 ? '0.00' : $normalized;
    }

    /**
     * Delivered value (grand_total) for active delivered orders in the range.
     *
     * @param  array{start_utc: mixed, end_utc: mixed}|null  $range
     */
    public function deliveredOrderTotal(?array $range = null, ?int $salesManagerId = null): string
    {
        $val = $this->activeOrdersQuery($range, $salesManagerId)
            ->whereNotNull('orders.delivered_at')
            ->selectRaw('COALESCE(SUM(orders.grand_total), 0) as total')
            ->value('total');

        return $this->normalizeMoney($val);
    }

    /**
     * Compute reconciled totals for a single Order model (uses eager-loaded paymentTransactions when available).
     *
     * @return array{
     *     is_active: bool,
     *     is_deleted: bool,
     *     counted: bool,
     *     order_total: string,
     *     items_total: string,
     *     collected: string,
     *     due: string
     * }
     */
    public function forOrder(Order $order): array
    {
        $isDeleted = $order->trashed();
        $isCancelled = $order->internal_status === OrderStatus::Cancelled;
        $isActive = ! $isDeleted && ! $isCancelled;

        $orderTotal = $this->normalizeMoney($order->grand_total);
        $itemsTotal = $this->normalizeMoney($order->sub_total);

        if (! $isActive) {
            return [
                'is_active' => false,
                'is_deleted' => $isDeleted,
                'counted' => false,
                'order_total' => $orderTotal,
                'items_total' => $itemsTotal,
                'collected' => '0.00',
                'due' => '0.00',
            ];
        }

        $collected = $this->verifiedCollectedForOrder($order);
        $due = bcsub($orderTotal, $collected, 2);

        return [
            'is_active' => true,
            'is_deleted' => false,
            'counted' => true,
            'order_total' => $orderTotal,
            'items_total' => $itemsTotal,
            'collected' => $collected,
            'due' => $due,
        ];
    }

    /**
     * Verified money received minus refunds for a single order.
     */
    public function verifiedCollectedForOrder(Order $order): string
    {
        $transactions = $order->relationLoaded('paymentTransactions')
            ? $order->paymentTransactions
            : $order->paymentTransactions()->get(['transaction_type', 'amount']);

        $total = '0.00';

        foreach ($transactions as $trx) {
            $type = $trx->transaction_type;
            $amt = $this->normalizeMoney($trx->amount);

            if ($type === TransactionType::Advance) {
                if ($order->is_payment_verified) {
                    $total = bcadd($total, $amt, 2);
                }
            } elseif ($type === TransactionType::DueCollection) {
                $total = bcadd($total, $amt, 2);
            } elseif ($type === TransactionType::Refund) {
                $absAmt = str_starts_with($amt, '-') ? substr($amt, 1) : $amt;
                $total = bcsub($total, $absAmt, 2);
            }
        }

        return $total;
    }

    public function collectedPercent(string $collected, string $orderTotal): ?float
    {
        if (bccomp($orderTotal, '0.00', 2) <= 0) {
            return null;
        }

        $pct = ((float) $collected / (float) $orderTotal) * 100;

        return max(0.0, min(100.0, round($pct, 1)));
    }

    public function normalizeMoney(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }
}
