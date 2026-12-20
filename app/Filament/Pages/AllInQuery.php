<?php

namespace App\Filament\Pages;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Services\AllInQueryService;
use App\Services\CatalogCacheService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class AllInQuery extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static ?string $navigationLabel = 'All in Query';

    protected static ?string $title = 'All in Query';

    protected static ?string $navigationGroup = 'Workspace';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.all-in-query';

    /** @var array<string, mixed> */
    public array $data = [];

    public int $page = 1;

    public string $modelSearch = '';

    public string $customerSearch = '';

    protected ?array $cachedQueryResult = null;

    public static function canAccess(): bool
    {
        return in_array(auth()->user()?->role, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::ShowroomManager,
            UserRole::SalesManager,
        ], true);
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function mount(): void
    {
        $now = ErpDate::nowDhaka();

        $this->data = [
            'query_type' => 'product',
            'product_id' => null,
            'category' => null,
            'payment_method' => null,
            'transaction_type' => null,
            'customer_id' => null,
            'status' => null,
            'fulfillment_source' => null,
            'preset' => 'this_month',
            'start_date' => $now->startOfMonth()->toDateString(),
            'end_date' => $now->toDateString(),
        ];
    }

    public function getAllowedModesProperty(): array
    {
        return app(AllInQueryService::class)->allowedModesForUser(auth()->user());
    }

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public function getModeTabsProperty(): array
    {
        $catalog = [
            'product' => ['label' => 'Models', 'icon' => 'cube'],
            'cash' => ['label' => 'Cash', 'icon' => 'banknotes'],
            'customer' => ['label' => 'Customers', 'icon' => 'users'],
            'delivery' => ['label' => 'Delivery', 'icon' => 'truck'],
            'expense' => ['label' => 'Expenses', 'icon' => 'receipt'],
        ];

        $allowed = $this->allowedModes;
        $tabs = [];
        foreach ($allowed as $key => $_label) {
            if (isset($catalog[$key])) {
                $tabs[$key] = $catalog[$key];
            }
        }

        return $tabs;
    }

    public function getActiveModeProperty(): string
    {
        return app(AllInQueryService::class)->normalizeMode(auth()->user(), $this->data['query_type'] ?? 'product');
    }

    /**
     * @return array<string, mixed>
     */
    public function getQueryResultProperty(): array
    {
        if ($this->cachedQueryResult !== null) {
            return $this->cachedQueryResult;
        }

        $user = auth()->user();
        $service = app(AllInQueryService::class);
        $state = $this->data;

        $mode = $service->normalizeMode($user, $state['query_type'] ?? 'product');
        $preset = (string) ($state['preset'] ?? 'this_month');
        $from = $state['start_date'] ?? null;
        $to = $state['end_date'] ?? null;

        return $this->cachedQueryResult = match ($mode) {
            'cash' => $service->queryCashCollection(
                $user,
                filled($state['payment_method'] ?? null) ? (string) $state['payment_method'] : null,
                filled($state['transaction_type'] ?? null) ? (string) $state['transaction_type'] : null,
                $preset,
                $from,
                $to,
                $this->page,
                50,
            ),
            'customer' => $service->queryCustomerSummary(
                $user,
                filled($state['customer_id'] ?? null) ? (int) $state['customer_id'] : null,
                $preset,
                $from,
                $to,
                $this->page,
                50,
            ),
            'delivery' => $service->queryDeliverySchedule(
                $user,
                filled($state['status'] ?? null) ? (string) $state['status'] : null,
                filled($state['fulfillment_source'] ?? null) ? (string) $state['fulfillment_source'] : null,
                $preset,
                $from,
                $to,
                $this->page,
                50,
            ),
            'expense' => $service->queryExpenseSummary(
                $user,
                $preset,
                $from,
                $to,
            ),
            default => $service->queryProductSummary(
                $user,
                filled($state['product_id'] ?? null) ? (int) $state['product_id'] : null,
                filled($state['category'] ?? null) ? (string) $state['category'] : null,
                $preset,
                $from,
                $to,
                $this->page,
                50,
            ),
        };
    }

    public function getFormattedRangeProperty(): string
    {
        $preset = (string) ($this->data['preset'] ?? 'this_month');
        if ($preset === 'all_time') {
            return 'All time, Asia/Dhaka';
        }

        $range = $this->queryResult['range'] ?? null;
        if (! is_array($range) || empty($range['from_dhaka']) || empty($range['to_dhaka'])) {
            return 'Asia/Dhaka';
        }

        try {
            $from = CarbonImmutable::parse($range['from_dhaka'], 'Asia/Dhaka');
            $to = CarbonImmutable::parse($range['to_dhaka'], 'Asia/Dhaka');

            if ($from->isSameDay($to)) {
                return $from->format('j M Y').', Asia/Dhaka';
            }

            if ($from->year === $to->year) {
                return $from->format('j M').' – '.$to->format('j M Y').', Asia/Dhaka';
            }

            return $from->format('j M Y').' – '.$to->format('j M Y').', Asia/Dhaka';
        } catch (\Throwable) {
            return $range['from_dhaka'].' – '.$range['to_dhaka'].', Asia/Dhaka';
        }
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function getActiveFilterChipsProperty(): array
    {
        $mode = $this->activeMode;
        $chips = [];

        if ($mode === 'product') {
            if (filled($this->data['product_id'] ?? null)) {
                $p = ProductCatalog::query()->find((int) $this->data['product_id']);
                $chips[] = [
                    'key' => 'product_id',
                    'label' => $p ? $p->model_code : 'Model #'.$this->data['product_id'],
                ];
            }
            if (filled($this->data['category'] ?? null)) {
                $chips[] = [
                    'key' => 'category',
                    'label' => (string) $this->data['category'],
                ];
            }
        } elseif ($mode === 'cash') {
            if (filled($this->data['payment_method'] ?? null)) {
                $enum = PaymentMethod::tryFrom((string) $this->data['payment_method']);
                $chips[] = [
                    'key' => 'payment_method',
                    'label' => $enum ? $enum->label() : (string) $this->data['payment_method'],
                ];
            }
            if (filled($this->data['transaction_type'] ?? null)) {
                $enum = TransactionType::tryFrom((string) $this->data['transaction_type']);
                $chips[] = [
                    'key' => 'transaction_type',
                    'label' => $enum ? $enum->label() : (string) $this->data['transaction_type'],
                ];
            }
        } elseif ($mode === 'customer') {
            if (filled($this->data['customer_id'] ?? null)) {
                $user = auth()->user();
                $cQuery = Customer::query()->whereKey((int) $this->data['customer_id']);
                if ($user?->isRole(UserRole::SalesManager)) {
                    $cQuery->where(function ($q) use ($user): void {
                        $q->where('created_by_id', $user->id)
                            ->orWhereHas('orders', fn ($oq) => $oq->where('sales_manager_id', $user->id));
                    });
                }
                $c = $cQuery->first();
                if ($c) {
                    $chips[] = [
                        'key' => 'customer_id',
                        'label' => $c->full_name,
                    ];
                }
            }
        } elseif ($mode === 'delivery') {
            if (filled($this->data['status'] ?? null)) {
                $val = (string) $this->data['status'];
                $label = $val === 'overdue'
                    ? 'Overdue'
                    : (OrderStatus::tryFrom($val)?->label() ?? $val);
                $chips[] = [
                    'key' => 'status',
                    'label' => $label,
                ];
            }
            if (filled($this->data['fulfillment_source'] ?? null)) {
                $enum = FulfillmentSource::tryFrom((string) $this->data['fulfillment_source']);
                $chips[] = [
                    'key' => 'fulfillment_source',
                    'label' => $enum ? $enum->label() : (string) $this->data['fulfillment_source'],
                ];
            }
        }

        return $chips;
    }

    public function getActiveFilterCountProperty(): int
    {
        return count($this->activeFilterChips);
    }

    public function getIsPersonalSalesScopeProperty(): bool
    {
        return auth()->user()?->isRole(UserRole::SalesManager) ?? false;
    }

    public function getHasModeFiltersProperty(): bool
    {
        return $this->activeMode !== 'expense';
    }

    /**
     * @return array<int, string>
     */
    public function getModelOptionsProperty(): array
    {
        $search = trim($this->modelSearch);
        if ($search !== '') {
            return ProductCatalog::query()
                ->where(function ($q) use ($search): void {
                    $q->where('model_code', 'like', "%{$search}%")
                        ->orWhere('model_name', 'like', "%{$search}%");
                })
                ->orderByDesc('is_active')
                ->orderBy('model_code')
                ->limit(50)
                ->get(['id', 'model_code', 'model_name'])
                ->mapWithKeys(fn (ProductCatalog $p): array => [
                    $p->id => "{$p->model_code} — {$p->model_name}",
                ])
                ->all();
        }

        return CatalogCacheService::allProductsCompact()
            ->take(150)
            ->mapWithKeys(fn (ProductCatalog $p): array => [
                $p->id => "{$p->model_code} — {$p->model_name}",
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function getCategoryOptionsProperty(): array
    {
        return ProductCategory::query()
            ->orderBy('name')
            ->pluck('name', 'name')
            ->merge(
                ProductCatalog::query()
                    ->whereNotNull('category')
                    ->distinct()
                    ->orderBy('category')
                    ->pluck('category', 'category')
            )
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function getCustomerOptionsProperty(): array
    {
        $search = trim($this->customerSearch);
        $user = auth()->user();
        $isSalesScope = $user?->isRole(UserRole::SalesManager) ?? false;

        $query = Customer::query()->select(['id', 'full_name', 'primary_phone', 'customer_code']);

        if ($isSalesScope && $user) {
            $query->where(function ($q) use ($user): void {
                $q->where('created_by_id', $user->id)
                    ->orWhereHas('orders', fn ($oq) => $oq->where('sales_manager_id', $user->id));
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('primary_phone', 'like', "%{$search}%")
                    ->orWhere('alt_phone', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%");
            })->limit(40);
        } else {
            $query->orderByDesc('id')->limit(50);
        }

        $options = $query->get()
            ->mapWithKeys(fn (Customer $c): array => [
                $c->id => "{$c->full_name} ({$c->primary_phone}) — {$c->customer_code}",
            ])
            ->all();

        $selectedId = filled($this->data['customer_id'] ?? null) ? (int) $this->data['customer_id'] : null;
        if ($selectedId && ! array_key_exists($selectedId, $options)) {
            $selectedQuery = Customer::query()->whereKey($selectedId);
            if ($isSalesScope && $user) {
                $selectedQuery->where(function ($q) use ($user): void {
                    $q->where('created_by_id', $user->id)
                        ->orWhereHas('orders', fn ($oq) => $oq->where('sales_manager_id', $user->id));
                });
            }
            $selected = $selectedQuery->first(['id', 'full_name', 'primary_phone', 'customer_code']);
            if ($selected) {
                $options = [$selected->id => "{$selected->full_name} ({$selected->primary_phone}) — {$selected->customer_code}"] + $options;
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public function getPaymentMethodOptionsProperty(): array
    {
        return collect(PaymentMethod::cases())
            ->mapWithKeys(fn (PaymentMethod $m): array => [$m->value => $m->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function getTransactionTypeOptionsProperty(): array
    {
        return collect(TransactionType::cases())
            ->mapWithKeys(fn (TransactionType $t): array => [$t->value => $t->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function getDeliveryStatusOptionsProperty(): array
    {
        return ['overdue' => 'Overdue Only'] + collect(OrderStatus::cases())
            ->mapWithKeys(fn (OrderStatus $s): array => [$s->value => $s->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function getFulfillmentSourceOptionsProperty(): array
    {
        return collect(FulfillmentSource::cases())
            ->mapWithKeys(fn (FulfillmentSource $f): array => [$f->value => $f->label()])
            ->all();
    }

    public function previousPage(): void
    {
        if ($this->page > 1) {
            $this->page--;
            $this->cachedQueryResult = null;
        }
    }

    public function nextPage(): void
    {
        $lastPage = (int) ($this->queryResult['pagination']['last_page'] ?? 1);
        if ($this->page < $lastPage) {
            $this->page++;
            $this->cachedQueryResult = null;
        }
    }

    public function switchMode(string $mode): void
    {
        $this->page = 1;
        $this->cachedQueryResult = null;
        $normalized = app(AllInQueryService::class)->normalizeMode(auth()->user(), $mode);
        $this->data['query_type'] = $normalized;

        if ($normalized === 'customer' && ($this->data['preset'] ?? null) === 'this_month') {
            $this->data['preset'] = 'all_time';
        }
    }

    public function setPreset(string $preset): void
    {
        $allowed = ['today', 'this_week', 'this_month', 'custom', 'all_time'];
        if (! in_array($preset, $allowed, true)) {
            return;
        }

        $this->page = 1;
        $this->cachedQueryResult = null;
        $this->data['preset'] = $preset;
    }

    public function applyCustomRange(?string $startDate, ?string $endDate): void
    {
        $this->page = 1;
        $this->cachedQueryResult = null;
        $this->data['preset'] = 'custom';
        if (filled($startDate)) {
            $this->data['start_date'] = $startDate;
        }
        if (filled($endDate)) {
            $this->data['end_date'] = $endDate;
        }
    }

    public function removeFilter(string $key): void
    {
        $allowedKeys = [
            'product_id',
            'category',
            'payment_method',
            'transaction_type',
            'customer_id',
            'status',
            'fulfillment_source',
        ];

        if (! in_array($key, $allowedKeys, true)) {
            return;
        }

        $this->data[$key] = null;
        if ($key === 'product_id') {
            $this->modelSearch = '';
        }
        if ($key === 'customer_id') {
            $this->customerSearch = '';
        }

        $this->page = 1;
        $this->cachedQueryResult = null;
    }

    public function clearModeFilters(): void
    {
        $mode = $this->activeMode;

        if ($mode === 'product') {
            $this->data['product_id'] = null;
            $this->data['category'] = null;
            $this->modelSearch = '';
        } elseif ($mode === 'cash') {
            $this->data['payment_method'] = null;
            $this->data['transaction_type'] = null;
        } elseif ($mode === 'customer') {
            $this->data['customer_id'] = null;
            $this->customerSearch = '';
        } elseif ($mode === 'delivery') {
            $this->data['status'] = null;
            $this->data['fulfillment_source'] = null;
        }

        $this->page = 1;
        $this->cachedQueryResult = null;
    }

    public function updatedDataQueryType(?string $value): void
    {
        $this->page = 1;
        $this->cachedQueryResult = null;
        if ($value === 'customer' && ($this->data['preset'] ?? null) === 'this_month') {
            $this->data['preset'] = 'all_time';
        }
    }

    public function updatedData(): void
    {
        $this->page = 1;
        $this->cachedQueryResult = null;
    }

    public function resetFilters(): void
    {
        $this->page = 1;
        $this->cachedQueryResult = null;
        $this->modelSearch = '';
        $this->customerSearch = '';
        $currentMode = $this->activeMode;
        $now = ErpDate::nowDhaka();

        $this->data = [
            'query_type' => $currentMode,
            'product_id' => null,
            'category' => null,
            'payment_method' => null,
            'transaction_type' => null,
            'customer_id' => null,
            'status' => null,
            'fulfillment_source' => null,
            'preset' => $currentMode === 'customer' ? 'all_time' : 'this_month',
            'start_date' => $now->startOfMonth()->toDateString(),
            'end_date' => $now->toDateString(),
        ];
    }

    public function formatMoney(string|float|int|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function percentOf(string|float|int|null $part, string|float|int|null $whole): ?int
    {
        $w = (float) ($whole ?? 0);
        if ($w <= 0) {
            return null;
        }

        $p = (float) ($part ?? 0);
        $pct = (int) round(($p / $w) * 100);

        return max(0, min(100, $pct));
    }

    public function statusTone(string $statusValue): string
    {
        return match ($statusValue) {
            OrderStatus::PendingApproval->value => 'amber',
            OrderStatus::CorrectionNeeded->value => 'rose',
            OrderStatus::OrderApproved->value => 'blue',
            OrderStatus::InProduction->value => 'indigo',
            OrderStatus::ProductionDone->value => 'teal',
            OrderStatus::PolishRunning->value => 'purple',
            OrderStatus::ReadyToDelivery->value => 'emerald',
            OrderStatus::Delivered->value => 'green',
            OrderStatus::ServicingRequired->value => 'orange',
            OrderStatus::Cancelled->value => 'gray',
            default => 'gray',
        };
    }
}
