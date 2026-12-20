<?php

namespace App\Console\Commands;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Services\NotificationService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DeliveryRemindersCommand extends Command
{
    protected $signature = 'erp:delivery-reminders';

    protected $description = 'Send delivery deadline reminder notifications (2 days and 1 day before expected delivery in Asia/Dhaka)';

    public function handle(NotificationService $notifications): int
    {
        $todayDhaka = ErpDate::nowDhaka()->startOfDay();
        $date2Days = $todayDhaka->copy()->addDays(2)->toDateString();
        $date1Day = $todayDhaka->copy()->addDay()->toDateString();

        $orders = Order::query()
            ->with(['customer:id,full_name', 'salesManager:id,role,name'])
            ->whereNotNull('expected_delivery_date')
            ->whereNotIn('internal_status', [
                OrderStatus::Delivered->value,
                OrderStatus::Cancelled->value,
            ])
            ->whereIn('expected_delivery_date', [$date2Days, $date1Day])
            ->orderBy('expected_delivery_date')
            ->orderBy('id')
            ->get();

        $sentOrders = 0;

        foreach ($orders as $order) {
            $deliveryDateStr = $order->expected_delivery_date?->toDateString();
            if ($deliveryDateStr !== $date2Days && $deliveryDateStr !== $date1Day) {
                continue;
            }

            $reminderType = $deliveryDateStr === $date1Day ? '1_day' : '2_days';

            // Atomic deduplication per order + reminder_type + expected_delivery_date
            $inserted = DB::table('delivery_reminders_sent')->insertOrIgnore([
                'order_id' => $order->id,
                'reminder_type' => $reminderType,
                'expected_delivery_date' => $deliveryDateStr,
                'sent_at' => now(),
            ]);

            if ($inserted === 0) {
                continue;
            }

            $deliveryCarbon = Carbon::parse($deliveryDateStr, ErpDate::displayTimezone());
            $customerName = trim((string) ($order->customer?->full_name ?: 'Customer'));
            $statusLabel = $order->internal_status->label();

            if ($reminderType === '1_day') {
                $title = "Only 1 day left · {$order->invoice_no}";
                $detail = "{$customerName} · Delivery: tomorrow ({$deliveryCarbon->format('j M')}) · Status: {$statusLabel}";
            } else {
                $title = "2 days left · {$order->invoice_no}";
                $detail = "{$customerName} · Delivery: {$deliveryCarbon->format('j M Y')} · Status: {$statusLabel}";
            }

            // 1. Showroom Managers (all matching orders) + single mirror to Super Admin
            $notifications->notifyRole(
                UserRole::ShowroomManager,
                $title,
                $detail,
                'delivery_reminder',
                $order->id,
                mirrorToSuperAdmin: true
            );

            // 2. Order's Sales Manager (own orders only; no extra Super Admin duplicate)
            if ($order->salesManager && $order->salesManager->isRole(UserRole::SalesManager)) {
                $notifications->notifyUser(
                    $order->salesManager,
                    $title,
                    $detail,
                    'delivery_reminder',
                    $order->id,
                    mirrorToSuperAdmin: false
                );
            }

            // 3. Factory Manager (ONLY factory orders whose production is not done yet)
            if (
                $order->fulfillment_source === FulfillmentSource::Factory
                && in_array($order->internal_status, [OrderStatus::OrderApproved, OrderStatus::InProduction], true)
            ) {
                $notifications->notifyRole(
                    UserRole::FactoryManager,
                    $title,
                    $detail,
                    'delivery_reminder',
                    $order->id,
                    mirrorToSuperAdmin: false
                );
            }

            $sentOrders++;
        }

        $this->info("Delivery reminders processed: {$sentOrders} order(s) notified.");

        return self::SUCCESS;
    }
}
