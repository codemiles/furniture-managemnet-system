<?php

namespace App\Filament\Widgets;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Filament\Pages\Reports;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use Filament\Widgets\Widget;

class MyWorkWidget extends Widget
{
    protected static string $view = 'filament.widgets.my-work-widget';

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    public function getColumnSpan(): int|string|array
    {
        $role = auth()->user()?->role;

        // Pair side-by-side with TopModelsChart on desktop for roles that see TopModelsChart.
        if (in_array($role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::SalesManager], true)) {
            return ['default' => 'full', 'lg' => 1];
        }

        // Full width single-row task strip on desktop for ShowroomManager & FactoryManager.
        return 'full';
    }

    public function getViewData(): array
    {
        $user = auth()->user();
        $role = $user?->role;
        $nowDhaka = ErpDate::nowDhaka();
        $todayDate = $nowDhaka->toDateString();
        [$todayStartUtc, $todayEndUtc] = ErpDate::dhakaDateRangeToUtc($todayDate, $todayDate);
        [$monthStartUtc, $monthEndUtc] = ErpDate::dhakaDateRangeToUtc(
            $nowDhaka->copy()->startOfMonth()->toDateString(),
            $todayDate
        );

        $ordersUrl = OrderResource::getUrl('index');
        $activeStatuses = [
            OrderStatus::OrderApproved->value,
            OrderStatus::InProduction->value,
            OrderStatus::ProductionDone->value,
            OrderStatus::PolishRunning->value,
            OrderStatus::ReadyToDelivery->value,
        ];

        $isPaired = in_array($role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::SalesManager], true);
        $items = [];

        if ($role === UserRole::SalesManager) {
            $pendingCount = Order::query()
                ->where('sales_manager_id', $user->id)
                ->where('internal_status', OrderStatus::PendingApproval->value)
                ->count();

            $correctionCount = Order::query()
                ->where('sales_manager_id', $user->id)
                ->where('internal_status', OrderStatus::CorrectionNeeded->value)
                ->count();

            $approvedMonthCount = Order::query()
                ->where('sales_manager_id', $user->id)
                ->whereNotNull('approved_at')
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('approved_at', [$monthStartUtc, $monthEndUtc])
                ->count();

            $items = [
                [
                    'label' => 'Pending approval',
                    'value' => (string) $pendingCount,
                    'url' => $ordersUrl.'?activeTab=pending',
                    'tone' => 'amber',
                    'icon' => 'clock',
                ],
                [
                    'label' => 'Correction needed',
                    'value' => (string) $correctionCount,
                    'url' => $ordersUrl.'?activeTab=correction',
                    'tone' => $correctionCount > 0 ? 'rose' : 'stone',
                    'icon' => 'alert',
                ],
                [
                    'label' => 'Approved this month',
                    'value' => (string) $approvedMonthCount,
                    'url' => $ordersUrl.'?activeTab=approved',
                    'tone' => 'emerald',
                    'icon' => 'check',
                ],
            ];
        } elseif ($role === UserRole::ShowroomManager) {
            $verifyCount = Order::query()
                ->where('internal_status', OrderStatus::PendingApproval->value)
                ->where('is_payment_verified', false)
                ->count();

            $toApproveCount = Order::query()
                ->where('internal_status', OrderStatus::PendingApproval->value)
                ->count();

            $readyCount = Order::query()
                ->where('internal_status', OrderStatus::ReadyToDelivery->value)
                ->count();

            $polishCount = Order::query()
                ->whereIn('internal_status', [OrderStatus::ProductionDone->value, OrderStatus::PolishRunning->value])
                ->count();

            $overdueCount = Order::query()
                ->whereIn('internal_status', $activeStatuses)
                ->whereDate('expected_delivery_date', '<', $todayDate)
                ->count();

            $items = [
                [
                    'label' => 'Payment to verify',
                    'value' => (string) $verifyCount,
                    'url' => $ordersUrl.'?activeTab=pending',
                    'tone' => $verifyCount > 0 ? 'amber' : 'stone',
                    'icon' => 'banknotes',
                ],
                [
                    'label' => 'To approve',
                    'value' => (string) $toApproveCount,
                    'url' => $ordersUrl.'?activeTab=pending',
                    'tone' => $toApproveCount > 0 ? 'blue' : 'stone',
                    'icon' => 'check',
                ],
                [
                    'label' => 'Polish & QC',
                    'value' => (string) $polishCount,
                    'url' => $ordersUrl.'?activeTab=approved',
                    'tone' => $polishCount > 0 ? 'amber' : 'stone',
                    'icon' => 'clock',
                ],
                [
                    'label' => 'Ready to deliver',
                    'value' => (string) $readyCount,
                    'url' => $ordersUrl.'?activeTab=approved&tableFilters[internal_status][value]='.OrderStatus::ReadyToDelivery->value,
                    'tone' => $readyCount > 0 ? 'emerald' : 'stone',
                    'icon' => 'truck',
                ],
                [
                    'label' => 'Overdue',
                    'value' => (string) $overdueCount,
                    'url' => $ordersUrl.'?activeTab=approved',
                    'tone' => $overdueCount > 0 ? 'rose' : 'stone',
                    'icon' => 'alert',
                ],
            ];
        } elseif ($role === UserRole::FactoryManager) {
            $newJobsCount = Order::query()
                ->where('fulfillment_source', FulfillmentSource::Factory->value)
                ->where('internal_status', OrderStatus::OrderApproved->value)
                ->whereNull('factory_understood_at')
                ->count();

            $inProdCount = Order::query()
                ->where('fulfillment_source', FulfillmentSource::Factory->value)
                ->where('internal_status', OrderStatus::InProduction->value)
                ->count();

            $doneTodayCount = Order::query()
                ->where('fulfillment_source', FulfillmentSource::Factory->value)
                ->where('internal_status', OrderStatus::ProductionDone->value)
                ->whereBetween('updated_at', [$todayStartUtc, $todayEndUtc])
                ->count();

            $items = [
                [
                    'label' => 'New jobs',
                    'value' => (string) $newJobsCount,
                    'url' => $ordersUrl.'?activeTab=new_jobs',
                    'tone' => $newJobsCount > 0 ? 'blue' : 'stone',
                    'icon' => 'clipboard',
                ],
                [
                    'label' => 'In production',
                    'value' => (string) $inProdCount,
                    'url' => $ordersUrl.'?activeTab=in_production',
                    'tone' => $inProdCount > 0 ? 'amber' : 'stone',
                    'icon' => 'wrench',
                ],
                [
                    'label' => 'Done today',
                    'value' => (string) $doneTodayCount,
                    'url' => $ordersUrl.'?activeTab=done',
                    'tone' => 'emerald',
                    'icon' => 'check',
                ],
            ];
        } else {
            // Admin & Super Admin
            $pendingCount = Order::query()
                ->where('internal_status', OrderStatus::PendingApproval->value)
                ->count();

            $readyCount = Order::query()
                ->where('internal_status', OrderStatus::ReadyToDelivery->value)
                ->count();

            $overdueCount = Order::query()
                ->whereIn('internal_status', $activeStatuses)
                ->whereDate('expected_delivery_date', '<', $todayDate)
                ->count();

            $todayCollection = (float) PaymentTransaction::query()
                ->join('orders', 'orders.id', '=', 'payment_transactions.order_id')
                ->whereNull('orders.deleted_at')
                ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
                ->whereBetween('payment_transactions.paid_at', [$todayStartUtc, $todayEndUtc])
                ->where(function ($q): void {
                    $q->where('payment_transactions.transaction_type', TransactionType::DueCollection->value)
                        ->orWhere('payment_transactions.transaction_type', TransactionType::Refund->value)
                        ->orWhere(function ($adv): void {
                            $adv->where('payment_transactions.transaction_type', TransactionType::Advance->value)
                                ->where('orders.is_payment_verified', true);
                        });
                })
                ->selectRaw("COALESCE(SUM(CASE WHEN payment_transactions.transaction_type = '".TransactionType::Refund->value."' THEN -ABS(payment_transactions.amount) ELSE payment_transactions.amount END), 0) as total")
                ->value('total');

            $items = [
                [
                    'label' => 'Pending approval',
                    'value' => (string) $pendingCount,
                    'url' => $ordersUrl.'?activeTab=pending',
                    'tone' => $pendingCount > 0 ? 'amber' : 'stone',
                    'icon' => 'clock',
                ],
                [
                    'label' => 'Ready to deliver',
                    'value' => (string) $readyCount,
                    'url' => $ordersUrl.'?activeTab=approved&tableFilters[internal_status][value]='.OrderStatus::ReadyToDelivery->value,
                    'tone' => $readyCount > 0 ? 'emerald' : 'stone',
                    'icon' => 'truck',
                ],
                [
                    'label' => 'Overdue',
                    'value' => (string) $overdueCount,
                    'url' => $ordersUrl.'?activeTab=approved',
                    'tone' => $overdueCount > 0 ? 'rose' : 'stone',
                    'icon' => 'alert',
                ],
                [
                    'label' => "Today's collection",
                    'value' => ErpMoney::format($todayCollection),
                    'url' => Reports::getUrl(),
                    'tone' => 'emerald',
                    'icon' => 'banknotes',
                ],
            ];
        }

        return [
            'items' => $items,
            'isPaired' => $isPaired,
            'itemCount' => count($items),
        ];
    }
}
