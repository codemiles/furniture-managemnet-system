<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\Carbon;

class DeliveryCountdown
{
    /**
     * Compute live calendar-day delivery countdown in Asia/Dhaka.
     * Returns null for cancelled or soft-deleted orders.
     *
     * @return array{text: string, tone: string, kind: string, days: ?int}|null
     */
    public static function forOrder(Order $order, ?Carbon $nowDhaka = null): ?array
    {
        if ($order->trashed() || $order->internal_status === OrderStatus::Cancelled) {
            return null;
        }

        if ($order->internal_status === OrderStatus::Delivered || $order->delivered_at !== null) {
            $date = $order->delivered_at
                ? ErpDate::formatDhaka($order->delivered_at, 'd M')
                : ($order->expected_delivery_date ? $order->expected_delivery_date->format('d M') : '');

            return [
                'text' => $date !== '' ? "Delivered {$date}" : 'Delivered',
                'tone' => 'calm',
                'kind' => 'delivered',
                'days' => null,
            ];
        }

        if (! $order->expected_delivery_date) {
            return null;
        }

        $today = ($nowDhaka
            ? $nowDhaka->copy()->timezone(ErpDate::displayTimezone())
            : ErpDate::nowDhaka()
        )->startOfDay();

        $target = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();
        $days = (int) $today->diffInDays($target, false);

        if ($days > 3) {
            return [
                'text' => "{$days} days left",
                'tone' => 'calm',
                'kind' => 'future',
                'days' => $days,
            ];
        }

        if ($days >= 2) {
            return [
                'text' => "{$days} days left",
                'tone' => 'amber',
                'kind' => 'soon',
                'days' => $days,
            ];
        }

        if ($days === 1) {
            return [
                'text' => 'Tomorrow',
                'tone' => 'amber',
                'kind' => 'tomorrow',
                'days' => 1,
            ];
        }

        if ($days === 0) {
            return [
                'text' => 'Due today',
                'tone' => 'rose',
                'kind' => 'today',
                'days' => 0,
            ];
        }

        $abs = abs($days);

        return [
            'text' => $abs === 1 ? 'Overdue by 1 day' : "Overdue by {$abs} days",
            'tone' => 'rose',
            'kind' => 'overdue',
            'days' => $days,
        ];
    }
}
