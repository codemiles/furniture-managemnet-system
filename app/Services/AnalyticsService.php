<?php

namespace App\Services;

use App\Enums\OrderStatus;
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

    public function __construct(
        private readonly OrderTotalsService $totals,
    ) {}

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
     * Compute reconciled KPIs + channel breakdown via the shared OrderTotalsService.
     * All three core amounts (Order Total, Collected, Due) share the exact same
     * active-orders set and created_at date range so Order Total - Collected = Due always holds.
     */
    public function getKpis(
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
        ?int $salesManagerId = null,
    ): array {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'kpis:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka'].'|'.($salesManagerId ?? 'all'));

        return $this->rememberAnalytics($cacheKey, function () use ($range, $salesManagerId): array {
            $summary = $this->totals->summarize($range, $salesManagerId);
            $totalDeliveredValue = $this->totals->deliveredOrderTotal($range, $salesManagerId);
            $cancelledAdvanceHeld = $this->totals->cancelledAdvanceHeld($range, $salesManagerId);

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
                'order_count' => $summary['order_count'],
                'total_order_value' => $summary['order_total'],
                'items_total' => $summary['items_total'],
                'total_delivered_value' => $totalDeliveredValue,
                'total_money_collected' => $summary['collected'],
                'collected_pct' => $summary['collected_pct'],
                'cancelled_advance_held' => $cancelledAdvanceHeld,
                'pending_collection_on_delivery' => $summary['due'],
                'recorded_expenses' => $recordedExpenses,
                'expense_breakdown' => [
                    'petty_cash' => number_format((float) $pettyCash, 2, '.', ''),
                    'servicing' => number_format((float) $servicingCosts, 2, '.', ''),
                    'khata' => number_format((float) $khataCosts, 2, '.', ''),
                ],
                'channels' => $summary['channels'],
            ];
        });
    }

    /**
     * Order Total vs Delivered Value vs Collection grouped by Dhaka calendar date (created_at basis).
     */
    public function getComparisonSeries(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'comparison:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka']);

        return $this->rememberAnalytics($cacheKey, function () use ($range): array {
            $buckets = [];
            $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

            if ($isMysql) {
                $ordersByDay = $this->totals->activeOrdersQuery($range)
                    ->selectRaw("DATE(CONVERT_TZ(orders.created_at, '+00:00', '+06:00')) as dhaka_date, COALESCE(SUM(orders.grand_total), 0) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                $deliveredByDay = $this->totals->activeOrdersQuery($range)
                    ->whereNotNull('orders.delivered_at')
                    ->selectRaw("DATE(CONVERT_TZ(orders.created_at, '+00:00', '+06:00')) as dhaka_date, COALESCE(SUM(orders.grand_total), 0) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                $collectedByDay = PaymentTransaction::query()
                    ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
                    ->whereNull('orders.deleted_at')
                    ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                    ->whereBetween('orders.created_at', [$range['start_utc'], $range['end_utc']])
                    ->where(function ($q): void {
                        $q->where('payment_transactions.transaction_type', TransactionType::DueCollection->value)
                            ->orWhere('payment_transactions.transaction_type', TransactionType::Refund->value)
                            ->orWhere(function ($adv): void {
                                $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                                    ->where('orders.is_payment_verified', true);
                            });
                    })
                    ->selectRaw("DATE(CONVERT_TZ(orders.created_at, '+00:00', '+06:00')) as dhaka_date, COALESCE(SUM(CASE WHEN payment_transactions.transaction_type = '".TransactionType::Refund->value."' THEN -ABS(payment_transactions.amount) ELSE payment_transactions.amount END), 0) as total")
                    ->groupBy('dhaka_date')
                    ->pluck('total', 'dhaka_date');

                foreach ($ordersByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['order'] = $this->totals->normalizeMoney($amt);
                }
                foreach ($deliveredByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['delivered'] = $this->totals->normalizeMoney($amt);
                }
                foreach ($collectedByDay as $dateKey => $amt) {
                    $buckets[(string) $dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $buckets[(string) $dateKey]['collected'] = $this->totals->normalizeMoney($amt);
                }
            } else {
                $orders = $this->totals->activeOrdersQuery($range)
                    ->with('paymentTransactions')
                    ->get();

                foreach ($orders as $order) {
                    $dateKey = ErpDate::toDhaka($order->created_at)->format('Y-m-d');
                    $buckets[$dateKey] ??= ['order' => '0.00', 'delivered' => '0.00', 'collected' => '0.00'];
                    $t = $this->totals->forOrder($order);
                    $buckets[$dateKey]['order'] = bcadd($buckets[$dateKey]['order'], $t['order_total'], 2);
                    $buckets[$dateKey]['collected'] = bcadd($buckets[$dateKey]['collected'], $t['collected'], 2);
                    if ($order->delivered_at !== null) {
                        $buckets[$dateKey]['delivered'] = bcadd($buckets[$dateKey]['delivered'], $t['order_total'], 2);
                    }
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
            $counts = $this->totals->activeOrdersQuery()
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

    public function getTopModels(
        string $preset = 'this_month',
        ?string $customFrom = null,
        ?string $customTo = null,
        int $limit = 7,
        ?int $salesManagerId = null,
    ): array {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'top_models:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka'].'|'.$limit.'|'.($salesManagerId ?? 'all'));

        return $this->rememberAnalytics($cacheKey, function () use ($range, $limit, $salesManagerId): array {
            return OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNull('orders.deleted_at')
                ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('orders.created_at', [$range['start_utc'], $range['end_utc']])
                ->when($salesManagerId !== null, fn ($q) => $q->where('orders.sales_manager_id', $salesManagerId))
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
                    'bdt' => $this->totals->normalizeMoney($r->total_bdt),
                ])
                ->all();
        });
    }

    public function getSalespersonPerformance(string $preset = 'this_month', ?string $customFrom = null, ?string $customTo = null): array
    {
        $range = $this->resolveDateRange($preset, $customFrom, $customTo);
        $cacheKey = 'sales_perf:'.sha1($range['from_dhaka'].'|'.$range['to_dhaka']);

        return $this->rememberAnalytics($cacheKey, function () use ($range): array {
            $rows = $this->totals->activeOrdersQuery($range)
                ->join('users', 'users.id', '=', 'orders.sales_manager_id')
                ->select(
                    'users.id',
                    'users.name',
                    DB::raw('COUNT(orders.id) as order_count'),
                    DB::raw('COALESCE(SUM(orders.grand_total), 0) as order_value')
                )
                ->groupBy('users.id', 'users.name')
                ->orderByDesc('order_value')
                ->get();

            return $rows->map(function ($r) use ($range): array {
                $summary = $this->totals->summarize($range, (int) $r->id);

                return [
                    'name' => $r->name,
                    'order_count' => (int) $r->order_count,
                    'order_value' => $this->totals->normalizeMoney($r->order_value),
                    'verified_advance' => $summary['collected'],
                ];
            })->all();
        });
    }

    public function getOverdueOrdersQuery()
    {
        $todayDhaka = ErpDate::nowDhaka()->toDateString();

        return $this->totals->activeOrdersQuery()
            ->with(['customer:id,customer_code,full_name,primary_phone', 'items:id,order_id,model_name_snapshot,quantity', 'salesManager:id,name'])
            ->whereNotNull('approved_at')
            ->whereNull('delivered_at')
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
            fn (): int => (int) $this->totals->activeOrdersQuery()
                ->whereNotNull('approved_at')
                ->whereNull('delivered_at')
                ->where('expected_delivery_date', '<', $todayDhaka)
                ->count()
        );
    }
}
