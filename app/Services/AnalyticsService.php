<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\ServicingTicket;
use App\Models\ShowroomExpense;
use App\Support\ErpDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    private const CACHE_VERSION_KEY = 'erp_analytics_version';

    public static function flushCache(): void
    {
        $current = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        Cache::forever(self::CACHE_VERSION_KEY, $current + 1);
    }

    private function rememberAnalytics(string $key, \Closure $resolver): array
    {
        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);

        return Cache::remember("erp_analytics:v{$version}:{$key}", 180, $resolver);
    }

    /**
     * Resolve global Dhaka preset or custom range into UTC bounds and Dhaka date strings.
     *
     * @return array{from_dhaka: string, to_dhaka: string, start_utc: Carbon, end_utc: Carbon}
     */
    public function resolveDateRange(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $nowDhaka = ErpDate::nowDhaka();

        [$fromDate, $toDate] = match ($preset) {
            'today' => [$nowDhaka->toDateString(), $nowDhaka->toDateString()],
            'this_week' => [$nowDhaka->copy()->startOfWeek()->toDateString(), $nowDhaka->copy()->endOfWeek()->toDateString()],
            'custom' => [
                $customFrom ?: $nowDhaka->copy()->startOfMonth()->toDateString(),
                $customTo ?: $nowDhaka->toDateString(),
            ],
            'all_time' => ['2020-01-01', $nowDhaka->copy()->addYear()->toDateString()],
            default => [$nowDhaka->copy()->startOfMonth()->toDateString(), $nowDhaka->toDateString()],
        };

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        [$startUtc, $endUtc] = ErpDate::dhakaDateRangeToUtc($fromDate, $toDate);

        return [
            'from_dhaka' => $fromDate,
            'to_dhaka' => $toDate,
            'start_utc' => $startUtc,
            'end_utc' => $endUtc,
        ];
    }

    /**
     * Compute the 5 executive KPIs + channel breakdown using exact Section 4.1 rules.
     */
    public function getKpis(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'kpis:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka']);

        return $this->rememberAnalytics($cacheKey, function () use ($range): array {
            $orderSums = Order::query()
                ->whereNotNull('approved_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('approved_at', [$range['start_utc'], $range['end_utc']])
                ->selectRaw('COALESCE(SUM(sub_total - discount), 0) as total_order_value')
                ->first();

            $totalOrderValue = (string) ($orderSums?->total_order_value ?? '0.00');

            $totalDeliveredValue = (string) (Order::query()
                ->whereNotNull('delivered_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('delivered_at', [$range['start_utc'], $range['end_utc']])
                ->selectRaw('COALESCE(SUM(sub_total - discount), 0) as total_delivered_value')
                ->value('total_delivered_value') ?? '0.00');

            $channelTotals = PaymentTransaction::query()
                ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
                ->whereNull('orders.deleted_at')
                ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('payment_transactions.paid_at', [$range['start_utc'], $range['end_utc']])
                ->where(function ($q): void {
                    $q->where('payment_transactions.transaction_type', TransactionType::DueCollection->value)
                        ->orWhere(function ($adv): void {
                            $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                                ->where('orders.is_payment_verified', true);
                        });
                })
                ->select('payment_transactions.payment_method', DB::raw('COALESCE(SUM(payment_transactions.amount), 0) as total'))
                ->groupBy('payment_transactions.payment_method')
                ->pluck('total', 'payment_transactions.payment_method')
                ->all();

            $cancelledAdvanceHeld = (string) (PaymentTransaction::query()
                ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
                ->whereNull('orders.deleted_at')
                ->where('orders.internal_status', OrderStatus::Cancelled->value)
                ->where('orders.is_payment_verified', true)
                ->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                ->whereBetween('payment_transactions.paid_at', [$range['start_utc'], $range['end_utc']])
                ->sum('payment_transactions.amount') ?? '0.00');

            $channels = [];
            $totalMoneyCollected = '0.00';
            foreach (PaymentMethod::cases() as $method) {
                $amt = number_format((float) ($channelTotals[$method->value] ?? 0), 2, '.', '');
                $channels[$method->value] = $amt;
                $totalMoneyCollected = bcadd($totalMoneyCollected, $amt, 2);
            }

            $pendingCollectionOnDelivery = (string) (Order::query()
                ->whereNotNull('approved_at')
                ->whereNull('delivered_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->sum('due_amount') ?? '0.00');

            $pettyCash = (string) (ShowroomExpense::query()
                ->whereBetween('expense_date', [$range['from_dhaka'], $range['to_dhaka']])
                ->sum('amount') ?? '0.00');

            $servicingCosts = (string) (ServicingTicket::query()
                ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
                ->sum('servicing_cost') ?? '0.00');

            $khataCosts = (string) (KhataLog::query()
                ->whereNotNull('total_amount')
                ->whereBetween('entry_date', [$range['from_dhaka'], $range['to_dhaka']])
                ->sum('total_amount') ?? '0.00');

            $recordedExpenses = bcadd(
                bcadd(
                    number_format((float) $pettyCash, 2, '.', ''),
                    number_format((float) $servicingCosts, 2, '.', ''),
                    2
                ),
                number_format((float) $khataCosts, 2, '.', ''),
                2
            );

            return [
                'range' => $range,
                'total_order_value' => number_format((float) $totalOrderValue, 2, '.', ''),
                'total_delivered_value' => number_format((float) $totalDeliveredValue, 2, '.', ''),
                'total_money_collected' => $totalMoneyCollected,
                'cancelled_advance_held' => number_format((float) $cancelledAdvanceHeld, 2, '.', ''),
                'pending_collection_on_delivery' => number_format((float) $pendingCollectionOnDelivery, 2, '.', ''),
                'recorded_expenses' => $recordedExpenses,
                'expense_breakdown' => [
                    'petty_cash' => number_format((float) $pettyCash, 2, '.', ''),
                    'servicing' => number_format((float) $servicingCosts, 2, '.', ''),
                    'khata' => number_format((float) $khataCosts, 2, '.', ''),
                ],
                'channels' => $channels,
            ];
        });
    }

    /**
     * Order Value vs Delivered Value vs Collection grouped by Dhaka calendar date.
     */
    public function getComparisonSeries(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'comparison:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka']);

        return $this->rememberAnalytics($cacheKey, function () use ($range): array {
            $buckets = [];
            $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

            if ($isMysql) {
                $ordersByDay = Order::query()
                    ->whereNotNull('approved_at')
                    ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('approved_at', [$range['start_utc'], $range['end_utc']])
                    ->selectRaw("DATE(CONVERT_TZ(approved_at, '+00:00', '+06:00')) as dhaka_date, SUM(sub_total - discount) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                $deliveredByDay = Order::query()
                    ->whereNotNull('delivered_at')
                    ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('delivered_at', [$range['start_utc'], $range['end_utc']])
                    ->selectRaw("DATE(CONVERT_TZ(delivered_at, '+00:00', '+06:00')) as dhaka_date, SUM(sub_total - discount) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                $collectedByDay = PaymentTransaction::query()
                    ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
                    ->whereNull('orders.deleted_at')
                    ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('payment_transactions.paid_at', [$range['start_utc'], $range['end_utc']])
                    ->where(function ($q): void {
                        $q->where('payment_transactions.transaction_type', TransactionType::DueCollection->value)
                            ->orWhere(function ($adv): void {
                                $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                                    ->where('orders.is_payment_verified', true);
                            });
                    })
                    ->selectRaw("DATE(CONVERT_TZ(payment_transactions.paid_at, '+00:00', '+06:00')) as dhaka_date, SUM(payment_transactions.amount) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                foreach ($ordersByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['order'] = number_format((float) $amt, 2, '.', '');
                }
                foreach ($deliveredByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['delivered'] = number_format((float) $amt, 2, '.', '');
                }
                foreach ($collectedByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['collected'] = number_format((float) $amt, 2, '.', '');
                }
            } else {
                $orders = Order::query()
                    ->whereNotNull('approved_at')
                    ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('approved_at', [$range['start_utc'], $range['end_utc']])
                    ->get(['approved_at', 'sub_total', 'discount']);

                $delivered = Order::query()
                    ->whereNotNull('delivered_at')
                    ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('delivered_at', [$range['start_utc'], $range['end_utc']])
                    ->get(['delivered_at', 'sub_total', 'discount']);

                $collections = PaymentTransaction::query()
                    ->whereBetween('paid_at', [$range['start_utc'], $range['end_utc']])
                    ->whereHas('order', fn ($o) => $o->where('internal_status', '!=', OrderStatus::Cancelled->value))
                    ->where(function ($q): void {
                        $q->where('transaction_type', TransactionType::DueCollection->value)
                            ->orWhere(function ($adv): void {
                                $adv->where('transaction_type', TransactionType::Advance->value)
                                    ->whereHas('order', fn ($o) => $o->where('is_payment_verified', true));
                            });
                    })
                    ->get(['paid_at', 'amount']);

                foreach ($orders as $o) {
                    $dateKey = ErpDate::toDhaka($o->approved_at)->format('Y-m-d');
                    $buckets[$dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $netSale = bcsub((string) $o->sub_total, (string) $o->discount, 2);
                    $buckets[$dateKey]['order'] = bcadd($buckets[$dateKey]['order'], $netSale, 2);
                }
                foreach ($delivered as $d) {
                    $dateKey = ErpDate::toDhaka($d->delivered_at)->format('Y-m-d');
                    $buckets[$dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $netSale = bcsub((string) $d->sub_total, (string) $d->discount, 2);
                    $buckets[$dateKey]['delivered'] = bcadd($buckets[$dateKey]['delivered'], $netSale, 2);
                }
                foreach ($collections as $c) {
                    $dateKey = ErpDate::toDhaka($c->paid_at)->format('Y-m-d');
                    $buckets[$dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[$dateKey]['collected'] = bcadd($buckets[$dateKey]['collected'], (string) $c->amount, 2);
                }
            }

            if ($buckets === []) {
                $todayKey = ErpDate::nowDhaka()->format('Y-m-d');
                $buckets[$todayKey] = ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
            }

            ksort($buckets);

            $spansYears = collect(array_keys($buckets))->map(fn (string $d): string => substr($d, 0, 4))->unique()->count() > 1;
            $labelFormat = $spansYears ? 'd M Y' : 'd M';

            $labels = [];
            $orderSeries = [];
            $deliveredSeries = [];
            $collectedSeries = [];

            foreach ($buckets as $dateKey => $vals) {
                $labels[] = Carbon::parse($dateKey, ErpDate::displayTimezone())->format($labelFormat);
                $orderSeries[] = round((float) $vals['order'], 2);
                $deliveredSeries[] = round((float) $vals['delivered'], 2);
                $collectedSeries[] = round((float) $vals['collected'], 2);
            }

            return [
                'labels' => $labels,
                'order' => $orderSeries,
                'delivered' => $deliveredSeries,
                'collected' => $collectedSeries,
            ];
        });
    }

    public function getStatusCounts(): array
    {
        return $this->rememberAnalytics('status_counts', function (): array {
            $counts = Order::query()
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->select('internal_status', DB::raw('COUNT(*) as total'))
                ->groupBy('internal_status')
                ->pluck('total', 'internal_status')
                ->all();

            $labels = [];
            $data = [];
            foreach (OrderStatus::cases() as $status) {
                if ($status === OrderStatus::Cancelled) {
                    continue;
                }
                $labels[] = $status->label();
                $data[] = (int) ($counts[$status->value] ?? 0);
            }

            return ['labels' => $labels, 'data' => $data];
        });
    }

    public function getTopModels(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null, int $limit = 7): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'top_models:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka'].'|'.$limit);

        return $this->rememberAnalytics($cacheKey, function () use ($range, $limit): array {
            return OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNull('orders.deleted_at')
                ->whereNotNull('orders.approved_at')
                ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('orders.approved_at', [$range['start_utc'], $range['end_utc']])
                ->select(
                    'order_items.model_code_snapshot',
                    'order_items.model_name_snapshot',
                    DB::raw('SUM(order_items.quantity) as total_units'),
                    DB::raw('SUM(order_items.line_total) as total_bdt')
                )
                ->groupBy('order_items.model_code_snapshot', 'order_items.model_name_snapshot')
                ->orderByDesc('total_bdt')
                ->limit($limit)
                ->get()
                ->map(fn ($r) => [
                    'model_code' => $r->model_code_snapshot,
                    'model_name' => $r->model_name_snapshot,
                    'units' => (int) $r->total_units,
                    'bdt' => number_format((float) $r->total_bdt, 2, '.', ''),
                ])
                ->all();
        });
    }

    public function getSalespersonPerformance(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'sales_perf:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka']);

        return $this->rememberAnalytics($cacheKey, function () use ($range): array {
            return Order::query()
                ->join('users', 'users.id', '=', 'orders.sales_manager_id')
                ->whereNotNull('orders.approved_at')
                ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('orders.approved_at', [$range['start_utc'], $range['end_utc']])
                ->select(
                    'users.id',
                    'users.name',
                    DB::raw('COUNT(orders.id) as order_count'),
                    DB::raw('SUM(orders.sub_total - orders.discount) as order_value'),
                    DB::raw('SUM(CASE WHEN orders.is_payment_verified = 1 THEN orders.advance_paid ELSE 0 END) as verified_advance')
                )
                ->groupBy('users.id', 'users.name')
                ->orderByDesc('order_value')
                ->get()
                ->map(fn ($r) => [
                    'name' => $r->name,
                    'order_count' => (int) $r->order_count,
                    'order_value' => number_format((float) $r->order_value, 2, '.', ''),
                    'verified_advance' => number_format((float) $r->verified_advance, 2, '.', ''),
                ])
                ->all();
        });
    }

    public function getOverdueOrdersQuery()
    {
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        return Order::query()
            ->with(['customer:id,customer_code,full_name,primary_phone', 'items:id,order_id,model_name_snapshot,quantity', 'salesManager:id,name'])
            ->whereNotNull('approved_at')
            ->whereNull('delivered_at')
            ->where('internal_status', '!=', OrderStatus::Cancelled->value)
            ->where('expected_delivery_date', '<', $todayDhaka)
            ->orderBy('expected_delivery_date');
    }

    public function getOverdueOrdersCount(): int
    {
        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        return (int) Cache::remember(
            "erp_analytics:v{$version}:overdue_count:{$todayDhaka}",
            180,
            fn (): int => (int) Order::query()
                ->whereNotNull('approved_at')
                ->whereNull('delivered_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->where('expected_delivery_date', '<', $todayDhaka)
                ->count()
        );
    }
}
