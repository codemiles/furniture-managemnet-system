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
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Page;

class AllInQuery extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static ?string $navigationLabel = 'All in Query';

    protected static ?string $title = 'All in Query';

    protected static ?string $navigationGroup = 'Workspace';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.all-in-query';

    public ?array $data = [];

    public int $page = 1;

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

    public function mount(): void
    {
        $this->form->fill([
            'query_type' => 'product',
            'product_id' => null,
            'category' => null,
            'payment_method' => null,
            'transaction_type' => null,
            'customer_id' => null,
            'status' => null,
            'fulfillment_source' => null,
            'preset' => 'this_month',
            'start_date' => ErpDate::nowDhaka()->startOfMonth()->toDateString(),
            'end_date' => ErpDate::nowDhaka()->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        $allowedModes = app(AllInQueryService::class)->allowedModesForUser(auth()->user());

        return $form
            ->schema([
                Section::make()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        // Product / Model Query filters
                        Select::make('product_id')
                            ->label('Model Code / Name')
                            ->placeholder('All Models — search by code or name...')
                            ->searchable()
                            ->options(fn (): array => CatalogCacheService::allProductsCompact()
                                ->take(150)
                                ->mapWithKeys(fn (ProductCatalog $p): array => [
                                    $p->id => "{$p->model_code} — {$p->model_name}",
                                ])
                                ->all())
                            ->getSearchResultsUsing(function (string $search): array {
                                return ProductCatalog::query()
                                    ->where(function ($q) use ($search): void {
                                        $q->where('model_code', 'like', "%{$search}%")
                                            ->orWhere('model_name', 'like', "%{$search}%");
                                    })
                                    ->orderByDesc('is_active')
                                    ->orderBy('model_code')
                                    ->limit(40)
                                    ->get()
                                    ->mapWithKeys(fn (ProductCatalog $p): array => [
                                        $p->id => "{$p->model_code} — {$p->model_name}",
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                $p = ProductCatalog::query()->find($value);

                                return $p ? "{$p->model_code} — {$p->model_name}" : null;
                            })
                            ->visible(fn (Get $get): bool => ($get('query_type') ?? 'product') === 'product')
                            ->live(),

                        Select::make('category')
                            ->label('Category')
                            ->placeholder('All Categories')
                            ->options(fn (): array => ProductCategory::query()
                                ->orderBy('name')
                                ->pluck('name', 'name')
                                ->merge(
                                    ProductCatalog::query()
                                        ->whereNotNull('category')
                                        ->distinct()
                                        ->orderBy('category')
                                        ->pluck('category', 'category')
                                )
                                ->all())
                            ->searchable()
                            ->visible(fn (Get $get): bool => ($get('query_type') ?? 'product') === 'product')
                            ->live(),

                        // Cash & Collection filters (Admin & Showroom only)
                        Select::make('payment_method')
                            ->label('Payment Channel')
                            ->placeholder('All Channels')
                            ->options(collect(PaymentMethod::cases())->mapWithKeys(fn (PaymentMethod $m) => [$m->value => $m->label()]))
                            ->visible(fn (Get $get): bool => $get('query_type') === 'cash' && array_key_exists('cash', $allowedModes))
                            ->live(),

                        Select::make('transaction_type')
                            ->label('Payment Type')
                            ->placeholder('All Types')
                            ->options(collect(TransactionType::cases())->mapWithKeys(fn (TransactionType $t) => [$t->value => $t->label()]))
                            ->visible(fn (Get $get): bool => $get('query_type') === 'cash' && array_key_exists('cash', $allowedModes))
                            ->live(),

                        // Customer filter
                        Select::make('customer_id')
                            ->label('Customer (Name, Phone or ID)')
                            ->placeholder('Search customer...')
                            ->searchable()
                            ->options(fn (): array => Customer::query()
                                ->orderByDesc('id')
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn (Customer $c): array => [
                                    $c->id => "{$c->full_name} ({$c->primary_phone}) — {$c->customer_code}",
                                ])
                                ->all())
                            ->getSearchResultsUsing(function (string $search): array {
                                return Customer::query()
                                    ->where(function ($q) use ($search): void {
                                        $q->where('full_name', 'like', "%{$search}%")
                                            ->orWhere('primary_phone', 'like', "%{$search}%")
                                            ->orWhere('customer_code', 'like', "%{$search}%");
                                    })
                                    ->limit(30)
                                    ->get()
                                    ->mapWithKeys(fn (Customer $c): array => [
                                        $c->id => "{$c->full_name} ({$c->primary_phone}) — {$c->customer_code}",
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                $c = Customer::query()->find($value);

                                return $c ? "{$c->full_name} ({$c->primary_phone}) — {$c->customer_code}" : null;
                            })
                            ->visible(fn (Get $get): bool => $get('query_type') === 'customer')
                            ->live(),

                        // Delivery & Status filters
                        Select::make('status')
                            ->label('Order Status')
                            ->placeholder('All Statuses')
                            ->options(
                                ['overdue' => 'Overdue Only'] +
                                collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->label()])->all()
                            )
                            ->visible(fn (Get $get): bool => $get('query_type') === 'delivery')
                            ->live(),

                        Select::make('fulfillment_source')
                            ->label('Fulfillment Source')
                            ->placeholder('All Sources')
                            ->options(collect(FulfillmentSource::cases())->mapWithKeys(fn (FulfillmentSource $f) => [$f->value => $f->label()]))
                            ->visible(fn (Get $get): bool => $get('query_type') === 'delivery')
                            ->live(),

                        // Common Date Range
                        Select::make('preset')
                            ->label('Date Range')
                            ->options([
                                'today' => 'Today',
                                'this_week' => 'This Week',
                                'this_month' => 'This Month',
                                'custom' => 'Custom Range',
                                'all_time' => 'All Time',
                            ])
                            ->default('this_month')
                            ->selectablePlaceholder(false)
                            ->live(),

                        DatePicker::make('start_date')
                            ->label('From Date (Dhaka)')
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->live(),

                        DatePicker::make('end_date')
                            ->label('To Date (Dhaka)')
                            ->visible(fn (Get $get): bool => $get('preset') === 'custom')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->live(),
                    ]),
            ])
            ->statePath('data');
    }

    public function getAllowedModesProperty(): array
    {
        return app(AllInQueryService::class)->allowedModesForUser(auth()->user());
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
        $state = $this->data ?? [];

        $mode = $service->normalizeMode($user, $state['query_type'] ?? 'product');
        $preset = (string) ($state['preset'] ?? 'this_month');
        $from = $state['start_date'] ?? null;
        $to = $state['end_date'] ?? null;

        return $this->cachedQueryResult = match ($mode) {
            'cash' => $service->queryCashCollection(
                $user,
                $state['payment_method'] ?? null,
                $state['transaction_type'] ?? null,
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
                $state['status'] ?? null,
                $state['fulfillment_source'] ?? null,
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
                $state['category'] ?? null,
                $preset,
                $from,
                $to,
                $this->page,
                50,
            ),
        };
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
        $currentMode = $this->activeMode;

        $this->form->fill([
            'query_type' => $currentMode,
            'product_id' => null,
            'category' => null,
            'payment_method' => null,
            'transaction_type' => null,
            'customer_id' => null,
            'status' => null,
            'fulfillment_source' => null,
            'preset' => $currentMode === 'customer' ? 'all_time' : 'this_month',
            'start_date' => ErpDate::nowDhaka()->startOfMonth()->toDateString(),
            'end_date' => ErpDate::nowDhaka()->toDateString(),
        ]);
    }
}
