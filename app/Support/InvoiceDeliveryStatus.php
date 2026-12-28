<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for approved-order invoice delivery status:
 * - 'not_sent'     : "Invoice not sent" (amber)
 * - 'sent'         : "Invoice sent · 28 Dec" (green, check icon)
 * - 'needs_update' : "Send updated invoice" (orange) — sent earlier, but total or delivery charge changed afterwards
 * - null           : Not yet approved, cancelled, or soft-deleted (no label shown)
 *
 * Uses existing whatsapp_logs rows + order_revisions + delivery-change status history.
 * Loads status for an entire page of orders in batch queries (zero N+1).
 */
class InvoiceDeliveryStatus
{
    /** @var list<string> */
    public const INVOICE_SENT_TYPES = [
        'invoice',
        'revised_invoice',
        'all_paid_invoice',
        'pdf_share',
        'invoice_marked_sent',
    ];

    public const INVOICE_UNSENT_TYPE = 'invoice_marked_not_sent';

    /** @var list<string> */
    public const ELIGIBLE_STATUSES = [
        OrderStatus::OrderApproved->value,
        OrderStatus::InProduction->value,
        OrderStatus::ProductionDone->value,
        OrderStatus::PolishRunning->value,
        OrderStatus::ReadyToDelivery->value,
        OrderStatus::Delivered->value,
        OrderStatus::ServicingRequired->value,
    ];

    public static function isEligible(Order $order): bool
    {
        if ($order->trashed()) {
            return false;
        }

        return in_array($order->internal_status->value, self::ELIGIBLE_STATUSES, true);
    }

    /**
     * Batch-compute invoice delivery status for a collection of orders (zero N+1).
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, ?array{
     *     state: 'not_sent'|'sent'|'needs_update',
     *     label: string,
     *     short_date: ?string,
     *     sent_at_dhaka: ?string,
     *     sent_by: ?string,
     *     tone: 'amber'|'emerald'|'orange'
     * }>
     */
    public static function forOrders(Collection $orders): array
    {
        $result = [];
        $eligibleIds = [];

        foreach ($orders as $order) {
            if (! self::isEligible($order)) {
                $result[$order->id] = null;
            } else {
                $eligibleIds[] = (int) $order->id;
            }
        }

        if ($eligibleIds === []) {
            return $result;
        }

        $allTypes = array_merge(self::INVOICE_SENT_TYPES, [self::INVOICE_UNSENT_TYPE]);

        // Query 1: Fetch all relevant invoice send/unsent log rows for these orders in one query
        $logRows = DB::table('whatsapp_logs')
            ->leftJoin('users', 'users.id', '=', 'whatsapp_logs.user_id')
            ->whereIn('whatsapp_logs.order_id', $eligibleIds)
            ->whereIn('whatsapp_logs.message_type', $allTypes)
            ->orderByDesc('whatsapp_logs.opened_at')
            ->orderByDesc('whatsapp_logs.id')
            ->get([
                'whatsapp_logs.id',
                'whatsapp_logs.order_id',
                'whatsapp_logs.message_type',
                'whatsapp_logs.opened_at',
                'users.name as user_name',
            ]);

        $latestLogByOrder = [];
        foreach ($logRows as $row) {
            $oid = (int) $row->order_id;
            if (! isset($latestLogByOrder[$oid])) {
                $latestLogByOrder[$oid] = $row;
            }
        }

        // Query 2: Latest price/delivery change timestamp per order (order_revisions + delivery charge updates)
        $revDates = DB::table('order_revisions')
            ->whereIn('order_id', $eligibleIds)
            ->selectRaw('order_id, MAX(created_at) as last_changed_at')
            ->groupBy('order_id')
            ->pluck('last_changed_at', 'order_id');

        $deliveryChangeDates = DB::table('order_status_history')
            ->whereIn('order_id', $eligibleIds)
            ->where('remarks', 'like', 'Delivery charge updated:%')
            ->selectRaw('order_id, MAX(created_at) as last_changed_at')
            ->groupBy('order_id')
            ->pluck('last_changed_at', 'order_id');

        foreach ($orders as $order) {
            $oid = (int) $order->id;
            if (! in_array($oid, $eligibleIds, true)) {
                continue;
            }

            $latestLog = $latestLogByOrder[$oid] ?? null;

            if ($latestLog && $latestLog->message_type === self::INVOICE_UNSENT_TYPE) {
                $result[$oid] = [
                    'state' => 'not_sent',
                    'label' => 'Invoice not sent',
                    'short_date' => null,
                    'sent_at_dhaka' => null,
                    'sent_by' => null,
                    'tone' => 'amber',
                ];

                continue;
            }

            $sentAt = null;
            $sentBy = null;

            if ($latestLog) {
                $sentAt = Carbon::parse($latestLog->opened_at);
                $sentBy = $latestLog->user_name ? (string) $latestLog->user_name : null;
            } elseif ($order->whatsapp_sent_at !== null) {
                $sentAt = Carbon::parse($order->whatsapp_sent_at);
            }

            if ($sentAt === null) {
                $result[$oid] = [
                    'state' => 'not_sent',
                    'label' => 'Invoice not sent',
                    'short_date' => null,
                    'sent_at_dhaka' => null,
                    'sent_by' => null,
                    'tone' => 'amber',
                ];

                continue;
            }

            $lastChangeAt = self::latestTimestamp($revDates[$oid] ?? null, $deliveryChangeDates[$oid] ?? null);
            $shortDate = ErpDate::formatDhaka($sentAt, 'd M');
            $sentAtDhaka = ErpDate::formatDhaka($sentAt, 'd M Y, h:i A');

            if ($lastChangeAt !== null && $lastChangeAt->greaterThan($sentAt)) {
                $result[$oid] = [
                    'state' => 'needs_update',
                    'label' => 'Send updated invoice',
                    'short_date' => $shortDate,
                    'sent_at_dhaka' => $sentAtDhaka,
                    'sent_by' => $sentBy,
                    'tone' => 'orange',
                ];
            } else {
                $result[$oid] = [
                    'state' => 'sent',
                    'label' => "Invoice sent · {$shortDate}",
                    'short_date' => $shortDate,
                    'sent_at_dhaka' => $sentAtDhaka,
                    'sent_by' => $sentBy,
                    'tone' => 'emerald',
                ];
            }
        }

        return $result;
    }

    /**
     * @return ?array{
     *     state: 'not_sent'|'sent'|'needs_update',
     *     label: string,
     *     short_date: ?string,
     *     sent_at_dhaka: ?string,
     *     sent_by: ?string,
     *     tone: 'amber'|'emerald'|'orange'
     * }
     */
    public static function forOrder(Order $order): ?array
    {
        return self::forOrders(collect([$order]))[$order->id] ?? null;
    }

    /**
     * Compute exact order IDs for 'invoice_sent' vs 'invoice_not_sent' (including 'needs_update')
     * on any base orders query in a single fast batch pass.
     *
     * @return array{sent_ids: list<int>, not_sent_ids: list<int>}
     */
    public static function partitionOrderIds(Builder $baseQuery): array
    {
        $orders = (clone $baseQuery)
            ->reorder()
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.internal_status', self::ELIGIBLE_STATUSES)
            ->get(['orders.id', 'orders.internal_status', 'orders.whatsapp_sent_at', 'orders.deleted_at']);

        if ($orders->isEmpty()) {
            return ['sent_ids' => [], 'not_sent_ids' => []];
        }

        $statuses = self::forOrders($orders);
        $sentIds = [];
        $notSentIds = [];

        foreach ($statuses as $oid => $info) {
            if ($info === null) {
                continue;
            }
            if ($info['state'] === 'sent') {
                $sentIds[] = (int) $oid;
            } else {
                // Both 'not_sent' and 'needs_update' belong in the "Invoice not sent" tab
                $notSentIds[] = (int) $oid;
            }
        }

        return ['sent_ids' => $sentIds, 'not_sent_ids' => $notSentIds];
    }

    private static function latestTimestamp(?string $a, ?string $b): ?Carbon
    {
        $ca = $a ? Carbon::parse($a) : null;
        $cb = $b ? Carbon::parse($b) : null;

        if ($ca && $cb) {
            return $ca->greaterThan($cb) ? $ca : $cb;
        }

        return $ca ?? $cb;
    }
}
