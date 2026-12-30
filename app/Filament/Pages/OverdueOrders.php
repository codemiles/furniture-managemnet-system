<?php

namespace App\Filament\Pages;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Services\AnalyticsService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\OrderStatusPresentation;
use App\Support\WhatsappLink;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

class OverdueOrders extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationLabel = 'Overdue Orders';

    protected static ?string $navigationGroup = 'Executive & Reports';

    protected static ?int $navigationSort = 50;

    protected static string $view = 'filament.pages.overdue-orders';

    #[Url(except: 'all')]
    public string $bucket = 'all';

    public static function canAccess(): bool
    {
        return in_array(auth()->user()?->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::ShowroomManager], true);
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(AnalyticsService::class)->getOverdueOrdersCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function setBucket(string $bucket): void
    {
        $allowed = ['all', '1_3', '4_7', '7_plus', 'due_today'];
        $this->bucket = in_array($bucket, $allowed, true) ? $bucket : 'all';
    }

    public function canSeePhone(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) !== true;
    }

    /**
     * Load all overdue + due-today orders once, compute exact bucket counts and filtered list.
     *
     * @return array{
     *     overdue_total: int,
     *     counts: array{all: int, '1_3': int, '4_7': int, '7_plus': int, due_today: int},
     *     orders: Collection<int, Order>
     * }
     */
    public function getOverdueDataProperty(): array
    {
        $todayDhaka = ErpDate::nowDhaka()->startOfDay();
        $todayStr = $todayDhaka->toDateString();

        $allCandidates = Order::query()
            ->with([
                'customer:id,customer_code,full_name,primary_phone',
                'items:id,order_id,model_code_snapshot,model_name_snapshot,quantity',
                'salesManager:id,name',
            ])
            ->where(function ($q) use ($todayStr): void {
                $q->overdue($todayStr)
                    ->orWhere(function ($todayQ) use ($todayStr): void {
                        $todayQ->whereNull('orders.deleted_at')
                            ->whereNull('orders.delivered_at')
                            ->whereNotIn('orders.internal_status', [
                                OrderStatus::Delivered->value,
                                OrderStatus::Cancelled->value,
                            ])
                            ->whereDate('orders.expected_delivery_date', '=', $todayStr);
                    });
            })
            ->orderBy('expected_delivery_date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $counts = [
            'all' => 0,
            '1_3' => 0,
            '4_7' => 0,
            '7_plus' => 0,
            'due_today' => 0,
        ];

        $filtered = collect();

        foreach ($allCandidates as $order) {
            $daysLate = ErpDate::dhakaDaysPast($order->expected_delivery_date, $todayDhaka);
            $order->setAttribute('_days_late', $daysLate);

            if ($daysLate === 0) {
                $counts['due_today']++;
                if ($this->bucket === 'due_today') {
                    $filtered->push($order);
                }

                continue;
            }

            $counts['all']++;
            if ($daysLate <= 3) {
                $counts['1_3']++;
            } elseif ($daysLate <= 7) {
                $counts['4_7']++;
            } else {
                $counts['7_plus']++;
            }

            $matches = match ($this->bucket) {
                '1_3' => $daysLate >= 1 && $daysLate <= 3,
                '4_7' => $daysLate >= 4 && $daysLate <= 7,
                '7_plus' => $daysLate > 7,
                'due_today' => false,
                default => true,
            };

            if ($matches) {
                $filtered->push($order);
            }
        }

        return [
            'overdue_total' => $counts['all'],
            'counts' => $counts,
            'orders' => $filtered,
        ];
    }

    public function modelsSummary(Order $order): string
    {
        $parts = [];
        foreach ($order->items as $item) {
            $label = trim((string) ($item->model_code_snapshot ?: $item->model_name_snapshot));
            if ($label !== '') {
                $qty = (int) ($item->quantity ?? 1);
                $parts[] = $qty > 1 ? "{$label} × {$qty}" : $label;
            }
        }

        return $parts !== [] ? implode(', ', array_slice($parts, 0, 2)).(count($parts) > 2 ? ' +'.(count($parts) - 2) : '') : 'Custom order';
    }

    public function statusBadge(Order $order): array
    {
        return OrderStatusPresentation::forOrder($order);
    }

    public function formatMoney(mixed $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function telUrl(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits !== '' ? 'tel:'.$digits : null;
    }

    public function whatsappUrl(?string $phone): ?string
    {
        return WhatsappLink::buildUrl($phone);
    }

    public function orderUrl(Order $order): string
    {
        return OrderResource::getUrl('view', ['record' => $order]);
    }
}
