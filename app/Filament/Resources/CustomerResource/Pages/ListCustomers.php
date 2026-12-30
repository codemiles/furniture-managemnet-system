<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\CustomerResource;
use App\Models\Customer;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\WhatsappLink;
use Carbon\Carbon;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected static string $view = 'filament.resources.customer-resource.pages.list-customers';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'newest')]
    public string $sort = 'newest';

    #[Url(except: 'all')]
    public string $quickFilter = 'all';

    public function getTitle(): string
    {
        return 'Customers';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['newest', 'name_asc', 'most_orders', 'highest_due'];
        if (! $this->canSeeMoney() && $sort === 'highest_due') {
            $sort = 'newest';
        }
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'newest';
        $this->resetPage();
    }

    public function setQuickFilter(string $filter): void
    {
        $allowed = ['all', 'has_due', 'recent', 'no_orders'];
        if (! $this->canSeeMoney() && $filter === 'has_due') {
            $filter = 'all';
        }
        $this->quickFilter = in_array($filter, $allowed, true) ? $filter : 'all';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->quickFilter = 'all';
        $this->sort = 'newest';
        $this->resetPage();
    }

    public function canCreateCustomer(): bool
    {
        return auth()->user()?->can('create', Customer::class) ?? false;
    }

    public function canEditCustomer(Customer $customer): bool
    {
        return auth()->user()?->can('update', $customer) ?? false;
    }

    public function canSeeMoney(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) !== true;
    }

    public function hasActiveSearchOrFilter(): bool
    {
        return trim($this->search) !== '' || $this->quickFilter !== 'all';
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'name_asc' => 'Name A–Z',
            'most_orders' => 'Most orders',
            'highest_due' => 'Highest due',
            default => 'Newest',
        };
    }

    private function scopedCustomerQuery(): Builder
    {
        return CustomerResource::getEloquentQuery();
    }

    private function applySalesOrderScope(Builder $orderQuery): Builder
    {
        $user = auth()->user();
        if ($user?->isRole(UserRole::SalesManager)) {
            $orderQuery->where('sales_manager_id', $user->id);
        }

        return $orderQuery;
    }

    /**
     * @return array{all: int, has_due: int, recent: int, no_orders: int}
     */
    public function getQuickFilterCounts(): array
    {
        $thirtyDaysAgoUtc = ErpDate::nowDhaka()->subDays(30)->startOfDay()->utc();
        $cancelled = OrderStatus::Cancelled->value;

        $allCount = $this->scopedCustomerQuery()->count();

        $hasDueCount = $this->canSeeMoney()
            ? $this->scopedCustomerQuery()
                ->whereHas('orders', fn (Builder $q) => $this->applySalesOrderScope($q)
                    ->where('internal_status', '!=', $cancelled)
                    ->where('due_amount', '>', 0))
                ->count()
            : 0;

        $recentCount = $this->scopedCustomerQuery()
            ->where(function (Builder $q) use ($thirtyDaysAgoUtc, $cancelled): void {
                $q->where('created_at', '>=', $thirtyDaysAgoUtc)
                    ->orWhereHas('orders', fn (Builder $oq) => $this->applySalesOrderScope($oq)
                        ->where('internal_status', '!=', $cancelled)
                        ->where('created_at', '>=', $thirtyDaysAgoUtc));
            })
            ->count();

        $noOrdersCount = $this->scopedCustomerQuery()
            ->whereDoesntHave('orders', fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled))
            ->count();

        return [
            'all' => $allCount,
            'has_due' => $hasDueCount,
            'recent' => $recentCount,
            'no_orders' => $noOrdersCount,
        ];
    }

    public function getCustomers(): LengthAwarePaginator
    {
        $cancelled = OrderStatus::Cancelled->value;
        $thirtyDaysAgoUtc = ErpDate::nowDhaka()->subDays(30)->startOfDay()->utc();

        $query = $this->scopedCustomerQuery()
            ->withCount([
                'orders as active_orders_count' => fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled),
            ])
            ->withSum([
                'orders as active_orders_total' => fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled),
            ], 'grand_total')
            ->withSum([
                'orders as active_orders_due' => fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled),
            ], 'due_amount')
            ->withMax([
                'orders as last_order_at' => fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled),
            ], 'created_at');

        if ($this->quickFilter === 'has_due' && $this->canSeeMoney()) {
            $query->whereHas('orders', fn (Builder $q) => $this->applySalesOrderScope($q)
                ->where('internal_status', '!=', $cancelled)
                ->where('due_amount', '>', 0));
        } elseif ($this->quickFilter === 'recent') {
            $query->where(function (Builder $q) use ($thirtyDaysAgoUtc, $cancelled): void {
                $q->where('created_at', '>=', $thirtyDaysAgoUtc)
                    ->orWhereHas('orders', fn (Builder $oq) => $this->applySalesOrderScope($oq)
                        ->where('internal_status', '!=', $cancelled)
                        ->where('created_at', '>=', $thirtyDaysAgoUtc));
            });
        } elseif ($this->quickFilter === 'no_orders') {
            $query->whereDoesntHave('orders', fn (Builder $q) => $this->applySalesOrderScope($q)->where('internal_status', '!=', $cancelled));
        }

        $search = trim($this->search);
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('full_name', 'like', '%'.$search.'%')
                    ->orWhere('primary_phone', 'like', '%'.$search.'%')
                    ->orWhere('alt_phone', 'like', '%'.$search.'%')
                    ->orWhere('customer_code', 'like', '%'.$search.'%');
            });
        }

        $effectiveSort = (! $this->canSeeMoney() && $this->sort === 'highest_due')
            ? 'newest'
            : $this->sort;

        match ($effectiveSort) {
            'name_asc' => $query->orderBy('full_name')->orderByDesc('id'),
            'most_orders' => $query->orderByDesc('active_orders_count')->orderBy('full_name'),
            'highest_due' => $query->orderByRaw('COALESCE(active_orders_due, 0) DESC')->orderBy('full_name'),
            default => $query->orderByDesc('id'),
        };

        return $query->paginate(50);
    }

    public function initialsFor(string $name): string
    {
        $clean = trim($name);
        if ($clean === '') {
            return 'CU';
        }
        $words = preg_split('/\s+/', $clean) ?: [];
        if (count($words) >= 2) {
            return strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1));
        }

        return strtoupper(mb_substr($clean, 0, 2));
    }

    public function avatarToneFor(int $id): string
    {
        $tones = ['amber', 'emerald', 'blue', 'violet', 'rose', 'stone'];

        return $tones[$id % count($tones)];
    }

    public function locationText(Customer $customer): string
    {
        $parts = array_filter([
            trim((string) ($customer->area_thana ?? '')),
            trim((string) ($customer->district ?? '')),
        ], fn (string $v): bool => $v !== '');

        return implode(', ', $parts);
    }

    public function formatMoney(float|int|string|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function formatLastOrderDate(?string $dateTime): string
    {
        if (! $dateTime) {
            return 'No orders';
        }

        return ErpDate::toDhaka(Carbon::parse($dateTime, 'UTC'))->format('d M Y');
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
}
