<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderTotalsService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\WhatsappLink;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Collection;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected static string $view = 'filament.resources.customer-resource.pages.view-customer';

    public function getTitle(): string
    {
        return (string) ($this->record->full_name ?? 'Customer Details');
    }

    public function canEditThisCustomer(): bool
    {
        return auth()->user()?->can('update', $this->record) ?? false;
    }

    public function canCreateOrder(): bool
    {
        return auth()->user()?->can('create', Order::class) ?? false;
    }

    public function canSeeMoney(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) !== true;
    }

    public function getNewOrderUrl(): string
    {
        return OrderResource::getUrl('create').'?customer_id='.$this->record->getKey();
    }

    public function getEditUrl(): string
    {
        return CustomerResource::getUrl('edit', ['record' => $this->record]);
    }

    public function getBackUrl(): string
    {
        return CustomerResource::getUrl('index');
    }

    /**
     * @return Collection<int, Order>
     */
    public function getCustomerOrders(): Collection
    {
        $user = auth()->user();

        return Order::query()
            ->where('customer_id', $this->record->getKey())
            ->when(
                $user?->isRole(UserRole::SalesManager),
                fn ($q) => $q->where('sales_manager_id', $user->id)
            )
            ->with([
                'items:id,order_id,model_code_snapshot,model_name_snapshot,quantity',
                'paymentTransactions:id,order_id,transaction_type,amount',
            ])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{orders_count: int, total_value: float, paid: float, due: float}
     */
    public function computeStats(Collection $orders): array
    {
        $totalsService = app(OrderTotalsService::class);
        $count = 0;
        $totalValue = '0.00';
        $paid = '0.00';
        $due = '0.00';

        foreach ($orders as $order) {
            $t = $totalsService->forOrder($order);
            if (! $t['counted']) {
                continue;
            }
            $count++;
            $totalValue = bcadd($totalValue, $t['order_total'], 2);
            $paid = bcadd($paid, $t['collected'], 2);
            $due = bcadd($due, $t['due'], 2);
        }

        return [
            'orders_count' => $count,
            'total_value' => (float) $totalValue,
            'paid' => (float) $paid,
            'due' => (float) $due,
        ];
    }

    public function formatAddress(): string
    {
        $parts = array_filter([
            trim((string) ($this->record->street_address ?? '')),
            trim((string) ($this->record->area_thana ?? '')),
            trim((string) ($this->record->district ?? '')),
        ], fn (string $v): bool => $v !== '');

        return implode(', ', $parts);
    }

    public function initials(): string
    {
        $clean = trim((string) ($this->record->full_name ?? ''));
        if ($clean === '') {
            return 'CU';
        }
        $words = preg_split('/\s+/', $clean) ?: [];
        if (count($words) >= 2) {
            return strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1));
        }

        return strtoupper(mb_substr($clean, 0, 2));
    }

    public function avatarTone(): string
    {
        $tones = ['amber', 'emerald', 'blue', 'violet', 'rose', 'stone'];

        return $tones[((int) $this->record->getKey()) % count($tones)];
    }

    public function whatsappUrl(?string $phone): ?string
    {
        return WhatsappLink::buildUrl($phone);
    }

    public function telUrl(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits !== '' ? 'tel:'.$digits : null;
    }

    public function formatMoney(float|int|string|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function formatDate(mixed $dateTime): string
    {
        if (! $dateTime) {
            return '';
        }

        return ErpDate::toDhaka($dateTime)->format('d M Y');
    }

    public function modelsSummary(Order $order): string
    {
        $parts = [];
        foreach ($order->items as $item) {
            $code = trim((string) ($item->model_code_snapshot ?: $item->model_name_snapshot));
            $qty = (int) ($item->quantity ?? 1);
            if ($code !== '') {
                $parts[] = $qty > 1 ? "{$code} × {$qty}" : $code;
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

    public function statusTone(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Delivered => 'emerald',
            OrderStatus::Cancelled, OrderStatus::CorrectionNeeded, OrderStatus::ServicingRequired => 'rose',
            OrderStatus::ReadyToDelivery, OrderStatus::OrderApproved => 'blue',
            default => 'amber',
        };
    }
}
