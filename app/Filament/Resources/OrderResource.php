<?php

namespace App\Filament\Resources;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Rules\BangladeshPhoneRule;
use App\Services\ActivityLogger;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Services\OrderWorkflowService;
use App\Services\SequenceService;
use App\Services\WhatsappMessageService;
use App\Support\BangladeshPhone;
use App\Support\ErpMoney;
use App\Support\WhatsappLink;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Support\Enums\Alignment;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationGroup = 'Orders & Billing';

    protected static ?int $navigationSort = 30;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'customer',
            'items',
            'salesManager:id,name',
        ]);

        if (auth()->user()?->isRole(UserRole::SalesManager)) {
            $query->where('orders.sales_manager_id', auth()->id());
        }

        if (auth()->user()?->isRole(UserRole::FactoryManager)) {
            $query
                ->where('fulfillment_source', FulfillmentSource::Factory->value)
                ->whereNotNull('approved_at')
                ->where(function (Builder $q): void {
                    $q->where('internal_status', '!=', OrderStatus::Cancelled->value)
                        ->orWhere(function (Builder $cancelledQ): void {
                            $cancelledQ->where('internal_status', OrderStatus::Cancelled->value)
                                ->whereIn('cancelled_from_status', [
                                    OrderStatus::InProduction->value,
                                    OrderStatus::ProductionDone->value,
                                    OrderStatus::PolishRunning->value,
                                    OrderStatus::ReadyToDelivery->value,
                                ]);
                        });
                });
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->extraAttributes(['class' => 'erp-sticky-mobile-actions'])
            ->schema([
                Forms\Components\View::make('filament.resources.order-resource.components.quick-fill-modal')
                    ->visible(fn ($livewire): bool => method_exists($livewire, 'canUseQuickFill') && $livewire->canUseQuickFill()),

                Forms\Components\Section::make('Customer & Fulfillment')
                    ->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                    ->schema([
                        Forms\Components\Hidden::make('use_new_customer')
                            ->default(false),

                        Forms\Components\Select::make('customer_id')
                            ->label('Customer (Search by Name, Phone, or ID)')
                            ->required(fn (Get $get): bool => ! (bool) $get('use_new_customer'))
                            ->live(condition: fn (Get $get): bool => (bool) $get('use_new_customer'))
                            ->afterStateUpdated(function ($state, Set $set): void {
                                if (filled($state)) {
                                    $set('use_new_customer', false);
                                }
                            })
                            ->searchable()
                            ->getSearchResultsUsing(function (string $search): array {
                                $query = Customer::query();

                                if (auth()->user()?->isRole(UserRole::SalesManager)) {
                                    $userId = (int) auth()->id();
                                    $query->where(function (Builder $scoped) use ($userId): void {
                                        $scoped->where('created_by_id', $userId)
                                            ->orWhereHas('orders', fn (Builder $oq) => $oq->where('sales_manager_id', $userId));
                                    });
                                }

                                return $query
                                    ->where(function (Builder $q) use ($search): void {
                                        $q->where('full_name', 'like', "%{$search}%")
                                            ->orWhere('primary_phone', 'like', "%{$search}%")
                                            ->orWhere('customer_code', 'like', "%{$search}%");
                                    })
                                    ->limit(25)
                                    ->get()
                                    ->mapWithKeys(fn (Customer $c) => [
                                        $c->id => "{$c->customer_code} — {$c->full_name} ({$c->primary_phone})",
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                $c = Customer::query()->find($value);

                                return $c ? "{$c->customer_code} — {$c->full_name} ({$c->primary_phone})" : null;
                            })
                            ->createOptionForm([
                                Forms\Components\TextInput::make('full_name')
                                    ->label('Name')
                                    ->required()
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('primary_phone')
                                    ->label('Phone / WhatsApp')
                                    ->tel()
                                    ->extraInputAttributes(['inputmode' => 'tel'])
                                    ->placeholder('01XXXXXXXXX')
                                    ->required()
                                    ->maxLength(30)
                                    ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                                    ->unique('customers', 'primary_phone')
                                    ->rules([new BangladeshPhoneRule]),
                                Forms\Components\TextInput::make('alt_phone')
                                    ->label('Secondary Phone (Optional)')
                                    ->tel()
                                    ->extraInputAttributes(['inputmode' => 'tel'])
                                    ->placeholder('01XXXXXXXXX')
                                    ->maxLength(30)
                                    ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                                    ->nullable()
                                    ->rules([new BangladeshPhoneRule]),
                                Forms\Components\TextInput::make('email')
                                    ->label('Email (Optional)')
                                    ->email()
                                    ->nullable()
                                    ->maxLength(255),
                            ])
                            ->createOptionUsing(function (array $data): int {
                                Gate::authorize('create', Customer::class);

                                $customer = Customer::query()->create([
                                    'customer_code' => app(SequenceService::class)->nextCustomerCode(),
                                    'full_name' => $data['full_name'],
                                    'primary_phone' => $data['primary_phone'],
                                    'alt_phone' => $data['alt_phone'] ?? null,
                                    'email' => $data['email'] ?? null,
                                    'created_by_id' => auth()->id(),
                                ]);

                                app(ActivityLogger::class)->log(
                                    'CUSTOMER_CREATED',
                                    "Created customer [{$customer->customer_code} - {$customer->full_name}] during order entry.",
                                    auth()->user(),
                                    'customer',
                                    $customer->id
                                );

                                return $customer->id;
                            })
                            ->columnSpan(['default' => 'full', 'lg' => 2]),

                        Forms\Components\Fieldset::make('New Customer (Filled by Quick Fill — saved on Submit)')
                            ->visible(fn (Get $get): bool => (bool) $get('use_new_customer') && blank($get('customer_id')))
                            ->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                            ->columnSpanFull()
                            ->schema([
                                Forms\Components\TextInput::make('new_customer_full_name')
                                    ->label('Customer Name')
                                    ->required(fn (Get $get): bool => (bool) $get('use_new_customer') && blank($get('customer_id')))
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('new_customer_phone')
                                    ->label('Phone / WhatsApp')
                                    ->tel()
                                    ->extraInputAttributes(['inputmode' => 'tel'])
                                    ->placeholder('01XXXXXXXXX')
                                    ->required(fn (Get $get): bool => (bool) $get('use_new_customer') && blank($get('customer_id')))
                                    ->maxLength(30)
                                    ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                                    ->rules([new BangladeshPhoneRule]),
                                Forms\Components\TextInput::make('new_customer_street_address')
                                    ->label('Street Address (Optional)')
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('new_customer_area_thana')
                                    ->label('Area / Thana (Optional)')
                                    ->maxLength(120),
                                Forms\Components\TextInput::make('new_customer_district')
                                    ->label('District (Optional)')
                                    ->maxLength(120),
                            ]),

                        Forms\Components\DatePicker::make('order_date')
                            ->label('Order Date')
                            ->placeholder('Select order date')
                            ->prefixIcon('heroicon-o-calendar')
                            ->default(fn () => now(config('erp.display_timezone', 'Asia/Dhaka'))->toDateString())
                            ->maxDate(fn () => now(config('erp.display_timezone', 'Asia/Dhaka'))->endOfDay())
                            ->native(false)
                            ->closeOnDateSelection()
                            ->helperText('Change if this order was taken on an earlier date.'),

                        Forms\Components\DatePicker::make('expected_delivery_date')
                            ->label('Expected Delivery Date')
                            ->placeholder('Select date')
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->required()
                            ->native(false)
                            ->closeOnDateSelection()
                            ->minDate(fn (string $operation) => $operation === 'create'
                                ? now(config('erp.display_timezone', 'Asia/Dhaka'))->startOfDay()
                                : null),

                        Forms\Components\Radio::make('fulfillment_source')
                            ->label('Fulfillment Source (One per Order)')
                            ->options(collect(FulfillmentSource::cases())->mapWithKeys(fn (FulfillmentSource $s) => [$s->value => $s->label()]))
                            ->default(FulfillmentSource::Factory->value)
                            ->inline()
                            ->required()
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('delivery_location')
                            ->label('Delivery Location')
                            ->placeholder('Full delivery address, area / thana, district...')
                            ->rows(2)
                            ->required()
                            ->maxLength(500)
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('invoice_note')
                            ->label('Customer / Invoice Note (Optional)')
                            ->placeholder('e.g. Deliver before 5 PM, special warranty or delivery note...')
                            ->helperText('Shown on the invoice')
                            ->rows(2)
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Order Items')
                    ->schema([
                        Forms\Components\Repeater::make('items')
                            ->minItems(1)
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->collapsible()
                            ->collapsed(fn (string $operation): bool => $operation === 'edit')
                            ->addActionLabel('+ Add Item')
                            ->itemLabel(function (array $state): string {
                                $productId = $state['product_id'] ?? null;
                                $product = $productId ? CatalogCacheService::activeProducts()->firstWhere('id', (int) $productId) : null;
                                $label = $product ? self::formatModelDisplayName($product->model_code, $product->model_name) : 'New Item';
                                $qty = max(1, (int) ($state['quantity'] ?? 1));
                                $price = (float) ($state['unit_price'] ?? 0);
                                $line = $qty * $price;

                                return $price > 0
                                    ? "{$label} · {$qty} × ৳".number_format($price, 0).' = ৳'.number_format($line, 0)
                                    : $label;
                            })
                            ->columns(['default' => 2, 'lg' => 4])
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Furniture Model')
                                    ->allowHtml()
                                    ->options(function (Get $get): array {
                                        $products = CatalogCacheService::activeProducts();
                                        $currentId = $get('product_id');
                                        if ($currentId && ! $products->contains('id', (int) $currentId)) {
                                            $archived = ProductCatalog::query()->find($currentId);
                                            if ($archived) {
                                                $products = $products->push($archived);
                                            }
                                        }

                                        return $products
                                            ->mapWithKeys(fn (ProductCatalog $p) => [
                                                $p->id => self::formatProductOptionHtml($p),
                                            ])
                                            ->all();
                                    })
                                    ->createOptionForm([
                                        Forms\Components\TextInput::make('model_code')
                                            ->label('Model Code')
                                            ->required()
                                            ->maxLength(64)
                                            ->unique('products_catalog', 'model_code')
                                            ->placeholder('e.g. SOFA-105'),
                                        Forms\Components\TextInput::make('model_name')
                                            ->label('Model Name')
                                            ->required()
                                            ->maxLength(255),
                                        Forms\Components\Select::make('category')
                                            ->label('Model Category')
                                            ->options(fn () => CatalogCacheService::activeCategoryOptions())
                                            ->searchable()
                                            ->required(),
                                        Forms\Components\TextInput::make('standard_price')
                                            ->label('Price (BDT)')
                                            ->numeric()
                                            ->minValue(0)
                                            ->step('0.01')
                                            ->prefix('BDT')
                                            ->required(),
                                        Forms\Components\FileUpload::make('thumbnail_url')
                                            ->label('Model Image')
                                            ->image()
                                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                            ->disk('public')
                                            ->directory('catalog-thumbnails')
                                            ->maxSize(15360)
                                            ->imageResizeMode('contain')
                                            ->imageResizeTargetWidth('1200'),
                                    ])
                                    ->createOptionUsing(function (array $data): int {
                                        Gate::authorize('create', ProductCatalog::class);

                                        $product = ProductCatalog::query()->create([
                                            'model_code' => strtoupper(trim((string) $data['model_code'])),
                                            'model_name' => $data['model_name'],
                                            'category' => $data['category'],
                                            'standard_price' => $data['standard_price'],
                                            'thumbnail_url' => $data['thumbnail_url'] ?? null,
                                            'is_active' => true,
                                        ]);

                                        app(ActivityLogger::class)->log(
                                            'CATALOG_CREATED',
                                            "Created catalog model [{$product->model_code} - {$product->model_name}] during order entry.",
                                            auth()->user(),
                                            'products_catalog',
                                            $product->id
                                        );

                                        return $product->id;
                                    })
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\TextInput::make('quantity')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->default(1)
                                    ->required()
                                    ->columnSpan(1)
                                    ->live(onBlur: true),

                                Forms\Components\TextInput::make('unit_price')
                                    ->label('Unit Price (BDT)')
                                    ->placeholder('Enter price')
                                    ->numeric()
                                    ->gt(0)
                                    ->step('0.01')
                                    ->extraInputAttributes(['inputmode' => 'decimal'])
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Please enter the unit price.',
                                        'gt' => 'Unit price must be greater than 0.',
                                    ])
                                    ->helperText(fn (Get $get): ?HtmlString => self::unitPriceHelperHtml($get('product_id'), $get('unit_price')))
                                    ->columnSpan(1)
                                    ->live(onBlur: true),

                                Forms\Components\Placeholder::make('model_preview')
                                    ->label('Selected Model Preview')
                                    ->visible(fn (Get $get): bool => filled($get('product_id')))
                                    ->content(function (Get $get): HtmlString|string {
                                        $product = $get('product_id') ? ProductCatalog::query()->find($get('product_id')) : null;
                                        if (! $product) {
                                            return '';
                                        }

                                        return new HtmlString(self::formatProductPreviewCardHtml($product));
                                    })
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('polish_color')
                                    ->label('Color / Polish')
                                    ->placeholder('e.g. Natural Lacquer, Dark Walnut')
                                    ->maxLength(100)
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\FileUpload::make('product_sample_photos')
                                    ->label('Product Sample')
                                    ->placeholder('📷 Add product sample photo')
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                    ->multiple()
                                    ->disk('local')
                                    ->directory('order-attachments')
                                    ->visibility('private')
                                    ->maxSize(15360)
                                    ->imageResizeTargetWidth('1280')
                                    ->helperText('Main photo of the furniture product for this item')
                                    ->extraAttributes(['class' => 'erp-order-upload erp-product-sample-upload'])
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\FileUpload::make('color_photos')
                                    ->label('Colour Sample')
                                    ->placeholder('📷 Add colour photo')
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                    ->multiple()
                                    ->disk('local')
                                    ->directory('order-attachments')
                                    ->visibility('private')
                                    ->maxSize(15360)
                                    ->imageResizeTargetWidth('1280')
                                    ->helperText(function ($state, $livewire): string {
                                        $hasPhotos = is_array($state) && count($state) > 0;
                                        if ($hasPhotos && property_exists($livewire, 'quickFillHasColorPhoto') && $livewire->quickFillHasColorPhoto) {
                                            return 'From Quick Fill · Photo attached (tap ✕ to remove)';
                                        }

                                        return 'Attach colour / polish sample photo for this item';
                                    })
                                    ->extraAttributes(['class' => 'erp-order-upload erp-color-photo-upload', 'data-qf-field' => 'color_photos'])
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\Select::make('wood_type')
                                    ->label('Wood Type')
                                    ->options([
                                        'Shegun' => 'Shegun',
                                        'Meheguni' => 'Meheguni',
                                    ])
                                    ->placeholder('Select wood type')
                                    ->columnSpan(['default' => 1, 'lg' => 2]),

                                Forms\Components\Select::make('size_type')
                                    ->label('Size')
                                    ->options([
                                        'Regular' => 'Regular',
                                        'Custom' => 'Custom',
                                    ])
                                    ->placeholder('Select size')
                                    ->live()
                                    ->afterStateUpdated(function ($state, Set $set): void {
                                        if ($state !== 'Custom') {
                                            $set('custom_size', null);
                                        }
                                    })
                                    ->columnSpan(['default' => 1, 'lg' => 2]),

                                Forms\Components\TextInput::make('custom_size')
                                    ->label('Custom Size')
                                    ->placeholder('e.g. 6 x 4 ft')
                                    ->maxLength(150)
                                    ->visible(fn (Get $get): bool => $get('size_type') === 'Custom')
                                    ->required(fn (Get $get): bool => $get('size_type') === 'Custom')
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\Textarea::make('custom_notes')
                                    ->label('Custom Notes')
                                    ->rows(2)
                                    ->columnSpan(['default' => 2, 'lg' => 2]),

                                Forms\Components\FileUpload::make('reference_files')
                                    ->label('Item Reference Images')
                                    ->placeholder('📷 Add reference photo')
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                    ->multiple()
                                    ->disk('local')
                                    ->directory('order-attachments')
                                    ->visibility('private')
                                    ->maxSize(15360)
                                    ->imageResizeTargetWidth('1600')
                                    ->panelLayout('grid')
                                    ->extraAttributes(['class' => 'erp-order-upload'])
                                    ->columnSpan(['default' => 2, 'lg' => 2]),
                            ]),

                        Forms\Components\FileUpload::make('reference_files')
                            ->label('Order-Level Reference Photos')
                            ->placeholder('📷 Add order reference photo')
                            ->image()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->multiple()
                            ->disk('local')
                            ->directory('order-attachments')
                            ->visibility('private')
                            ->maxSize(15360)
                            ->imageResizeTargetWidth('1600')
                            ->panelLayout('grid')
                            ->extraAttributes(['class' => 'erp-order-upload']),
                    ]),

                Forms\Components\Section::make('Pricing & Advance Payment')
                    ->columns(['default' => 2, 'lg' => 3])
                    ->schema([
                        Forms\Components\TextInput::make('advance_paid')
                            ->label('Advance Collected (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->columnSpan(1)
                            ->live(onBlur: true),

                        Forms\Components\TextInput::make('discount')
                            ->label('Discount (BDT)')
                            ->placeholder('0')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->extraInputAttributes(['inputmode' => 'decimal'])
                            ->dehydrateStateUsing(fn ($state): string => filled($state) ? (string) $state : '0.00')
                            ->formatStateUsing(fn ($state) => (is_numeric($state) && (float) $state > 0) ? $state : null)
                            ->columnSpan(1)
                            ->live(onBlur: true),

                        Forms\Components\TextInput::make('delivery_charge')
                            ->label('Delivery Charge (BDT)')
                            ->placeholder(fn (Get $get): string => (bool) $get('is_free_delivery') ? 'Free' : 'Not decided yet')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->disabled(fn (Get $get): bool => (bool) $get('is_free_delivery'))
                            ->dehydrated(true)
                            ->dehydrateStateUsing(fn ($state, Get $get): string => ((bool) $get('is_free_delivery') || ! filled($state)) ? '0.00' : (string) $state)
                            ->formatStateUsing(fn ($state) => (is_numeric($state) && (float) $state > 0) ? $state : null)
                            ->afterStateUpdated(function ($state, Set $set): void {
                                if (filled($state) && is_numeric($state) && (float) $state > 0) {
                                    $set('is_free_delivery', false);
                                }
                            })
                            ->columnSpan(1)
                            ->live(onBlur: true),

                        Forms\Components\TextInput::make('mattress_price')
                            ->label('Mattress (optional)')
                            ->prefix('৳')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->placeholder('0')
                            ->extraInputAttributes(['inputmode' => 'decimal'])
                            ->dehydrateStateUsing(fn ($state): string => filled($state) ? (string) $state : '0.00')
                            ->formatStateUsing(fn ($state) => (is_numeric($state) && (float) $state > 0) ? $state : null)
                            ->columnSpan(1)
                            ->live(onBlur: true),

                        Forms\Components\Checkbox::make('is_free_delivery')
                            ->label('Free delivery (included in product price)')
                            ->default(false)
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set): void {
                                if ((bool) $state) {
                                    $set('delivery_charge', null);
                                }
                            })
                            ->columnSpanFull(),

                        Forms\Components\Select::make('advance_payment_method')
                            ->label('Advance Payment Method')
                            ->options(collect(PaymentMethod::cases())->mapWithKeys(fn (PaymentMethod $m) => [$m->value => $m->label()]))
                            ->required(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0)
                            ->visible(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0)
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('advance_reference_note')
                            ->label('Advance Reference / TrxID (Optional)')
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0)
                            ->columnSpanFull(),

                        Forms\Components\Placeholder::make('order_totals_summary_card')
                            ->hiddenLabel()
                            ->columnSpanFull()
                            ->content(function (Get $get): HtmlString {
                                $sub = self::computeSubTotal($get('items') ?? []);
                                $discount = (float) ($get('discount') ?? 0);
                                $mattress = (float) ($get('mattress_price') ?? 0);
                                $rawDel = $get('delivery_charge');
                                $isFreeDelivery = (bool) ($get('is_free_delivery') ?? false);
                                $delivery = (! $isFreeDelivery && filled($rawDel) && is_numeric($rawDel) && (float) $rawDel > 0)
                                    ? (float) $rawDel
                                    : 0.0;
                                $grand = self::computeGrandTotal($get);
                                $advance = (float) ($get('advance_paid') ?? 0);
                                $due = max(0, $grand - $advance);
                                $fmt = static fn (float $v): string => ErpMoney::format($v);
                                $mattressCell = $mattress > 0
                                    ? '<div class="erp-ot-cell"><div class="erp-ot-label">Mattress</div><div class="erp-ot-val erp-money">'.$fmt($mattress).'</div></div>'
                                    : '';
                                $deliveryDisplay = $isFreeDelivery ? 'Free' : ($delivery > 0 ? $fmt($delivery) : 'Not decided yet');

                                return new HtmlString(
                                    '<div class="erp-order-totals-grid">'
                                    .'<div class="erp-ot-cell"><div class="erp-ot-label">Sub-Total</div><div class="erp-ot-val erp-money">'.$fmt($sub).'</div></div>'
                                    .'<div class="erp-ot-cell"><div class="erp-ot-label">Discount</div><div class="erp-ot-val erp-money">'.$fmt($discount).'</div></div>'
                                    .$mattressCell
                                    .'<div class="erp-ot-cell"><div class="erp-ot-label">Delivery</div><div class="erp-ot-val erp-money">'.$deliveryDisplay.'</div></div>'
                                    .'<div class="erp-ot-cell erp-ot-emphasis"><div class="erp-ot-label">Grand Total</div><div class="erp-ot-val erp-ot-grand erp-money">'.$fmt($grand).'</div></div>'
                                    .'<div class="erp-ot-cell"><div class="erp-ot-label">Advance</div><div class="erp-ot-val erp-ot-paid erp-money">'.$fmt($advance).'</div></div>'
                                    .'<div class="erp-ot-cell erp-ot-emphasis"><div class="erp-ot-label">Due</div><div class="erp-ot-val erp-ot-due erp-money">'.$fmt($due).'</div></div>'
                                    .'</div>'
                                );
                            }),
                        Forms\Components\Textarea::make('quick_fill_extra_notes')
                            ->label('Extra Notes from Quick Fill')
                            ->helperText('Additional text from Quick Fill that did not match a specific field. Shown in the Short Summary.')
                            ->rows(2)
                            ->visible(fn (Get $get): bool => filled($get('quick_fill_extra_notes')))
                            ->dehydrated(true)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Internal Note (Staff Only)')
                    ->description('Private note for showroom & factory staff. Never shown to customers.')
                    ->schema([
                        Forms\Components\Textarea::make('internal_note')
                            ->label('Internal Note')
                            ->placeholder('Optional staff note (e.g. delivery instructions, special request)...')
                            ->rows(2)
                            ->maxLength(2000),

                        Forms\Components\Hidden::make('internal_voice_note_path'),
                        Forms\Components\Hidden::make('internal_voice_note_mime'),
                        Forms\Components\Hidden::make('internal_voice_note_duration_seconds'),

                        Forms\Components\View::make('filament.components.order-voice-note-recorder'),

                        Forms\Components\Radio::make('internal_note_recipient_scope')
                            ->label('Send to')
                            ->options([
                                'everyone' => 'Everyone (all staff who can view this order)',
                                'selected' => 'Selected staff',
                            ])
                            ->default('everyone')
                            ->inline()
                            ->live(),

                        Forms\Components\Select::make('internal_note_recipient_ids')
                            ->label('Choose recipients')
                            ->multiple()
                            ->searchable()
                            ->visible(fn (Get $get): bool => ($get('internal_note_recipient_scope') ?? 'everyone') === 'selected')
                            ->options(fn (): array => User::query()
                                ->where('status', UserStatus::Active->value)
                                ->where('id', '!=', auth()->id() ?? 0)
                                ->orderBy('name')
                                ->get(['id', 'name', 'role'])
                                ->mapWithKeys(fn (User $u): array => [$u->id => "{$u->name} ({$u->role->label()})"])
                                ->all())
                            ->helperText('Only active staff who can view this order will be alerted.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginated([25, 50])
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('invoice_no')
                            ->label('Invoice No')
                            ->searchable()
                            ->sortable()
                            ->weight('bold'),
                        Tables\Columns\TextColumn::make('customer.full_name')
                            ->label('Customer')
                            ->searchable()
                            ->color('gray'),
                        Tables\Columns\TextColumn::make('customer.customer_code')
                            ->label('Cust ID')
                            ->searchable()
                            ->size('xs')
                            ->color('gray')
                            ->visibleFrom('md')
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                    ])->space(1),

                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('model_name_summary')
                            ->label('Model Name')
                            ->description('Model Name', position: 'above')
                            ->state(fn (Order $record): string => $record->items
                                ->pluck('model_code_snapshot')
                                ->filter()
                                ->implode(', '))
                            ->placeholder('—')
                            ->wrap()
                            ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true),
                        Tables\Columns\TextColumn::make('karigor_name')
                            ->label('Karigor Name')
                            ->state(fn (Order $record): string => 'Karigor Name: '.($record->karigor_name ?: '—'))
                            ->searchable()
                            ->size('xs')
                            ->color('gray')
                            ->visibleFrom('md')
                            ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true),
                        Tables\Columns\TextColumn::make('grand_total')
                            ->label('Grand Total')
                            ->money('BDT')
                            ->sortable()
                            ->weight('semibold')
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                        Tables\Columns\TextColumn::make('due_amount')
                            ->label('Due')
                            ->formatStateUsing(fn ($state): string => 'Due: BDT '.number_format((float) $state, 2))
                            ->size('xs')
                            ->color('warning')
                            ->sortable()
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                    ])->space(1),

                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('internal_status')
                            ->label('Status')
                            ->badge()
                            ->color(fn (OrderStatus $state, Order $record): string => match ($state) {
                                OrderStatus::PendingApproval => 'warning',
                                OrderStatus::CorrectionNeeded => 'danger',
                                OrderStatus::OrderApproved => $record->factory_understood_at !== null ? 'primary' : 'info',
                                OrderStatus::ReadyToDelivery => 'info',
                                OrderStatus::Delivered => 'success',
                                OrderStatus::Cancelled => 'gray',
                                default => 'primary',
                            })
                            ->formatStateUsing(fn (OrderStatus $state, Order $record): string => $record->displayStatusLabel()),
                        Tables\Columns\TextColumn::make('payment_status')
                            ->badge()
                            ->color(fn (PaymentStatus $state): string => match ($state) {
                                PaymentStatus::AllPaid => 'success',
                                PaymentStatus::PartialPaid => 'warning',
                                PaymentStatus::Forfeited => 'danger',
                                default => 'gray',
                            })
                            ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                            ->visibleFrom('md')
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                        Tables\Columns\TextColumn::make('qc_status')
                            ->label('Quality Check')
                            ->badge()
                            ->state(function (Order $record): ?string {
                                if ($record->showroom_qc_verified_at !== null || $record->factory_qc_verified_at !== null) {
                                    return 'Quality Verified';
                                }

                                return null;
                            })
                            ->color('success'),
                        Tables\Columns\TextColumn::make('expected_delivery_date')
                            ->label('Delivery Date')
                            ->date('d M Y')
                            ->size('xs')
                            ->color('gray')
                            ->sortable(),
                    ])->space(1)->alignment(Alignment::End),
                ])->from('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('internal_status')
                    ->label('Status')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->label()])),
                Tables\Filters\SelectFilter::make('fulfillment_source')
                    ->label('Source')
                    ->options(collect(FulfillmentSource::cases())->mapWithKeys(fn (FulfillmentSource $s) => [$s->value => $s->label()])),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->button()->size('sm'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make()
                        ->using(fn (Order $record): bool => app(OrderWorkflowService::class)->deleteOrderBeforeApproval(auth()->user(), $record)),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Order Overview')
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        Infolists\Components\TextEntry::make('invoice_no')->label('Invoice No')->weight('bold'),
                        Infolists\Components\TextEntry::make('internal_status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (OrderStatus $state, Order $record): string => $record->displayStatusLabel()),
                        Infolists\Components\TextEntry::make('payment_status')
                            ->label('Payment Status')
                            ->badge()
                            ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                        Infolists\Components\IconEntry::make('is_payment_verified')
                            ->label('Payment Verified')
                            ->boolean()
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                        Infolists\Components\TextEntry::make('fulfillment_source')
                            ->label('Fulfillment Source')
                            ->formatStateUsing(fn (FulfillmentSource $state): string => $state->label()),
                        Infolists\Components\TextEntry::make('expected_delivery_date')->date('d M Y'),
                        Infolists\Components\TextEntry::make('karigor_name')->label('Karigor')->placeholder('—'),
                        Infolists\Components\TextEntry::make('salesManager.name')->label('Sales Manager'),
                        Infolists\Components\TextEntry::make('approved_at')
                            ->label('Approved At (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder('Not yet approved'),
                        Infolists\Components\TextEntry::make('factory_understood_at')
                            ->label('Factory Understood (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder('Pending acknowledgment')
                            ->visible(fn (Order $record): bool => $record->fulfillment_source === FulfillmentSource::Factory),
                        Infolists\Components\TextEntry::make('factory_qc_verified_badge')
                            ->label('Factory Quality Check')
                            ->badge()
                            ->state(fn (Order $record): string => $record->factory_qc_verified_at !== null ? 'Quality Verified' : 'Pending QC')
                            ->color(fn (string $state): string => $state === 'Quality Verified' ? 'success' : 'gray')
                            ->visible(fn (Order $record): bool => $record->fulfillment_source === FulfillmentSource::Factory),
                        Infolists\Components\TextEntry::make('showroom_qc_verified_badge')
                            ->label('Showroom Quality Check')
                            ->badge()
                            ->state(fn (Order $record): string => $record->showroom_qc_verified_at !== null ? 'Quality Verified' : 'Pending QC')
                            ->color(fn (string $state): string => $state === 'Quality Verified' ? 'success' : 'gray')
                            ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && $record->approved_at !== null),
                        Infolists\Components\TextEntry::make('whatsapp_sent_at')
                            ->label('WhatsApp Opened (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder('Not opened yet')
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                    ]),

                Infolists\Components\Section::make('Customer WhatsApp Updates')
                    ->description('Click-to-chat customer messages (tracks last opened time & staff)')
                    ->visible(fn (): bool => WhatsappMessageService::canUse(auth()->user()))
                    ->schema([
                        Infolists\Components\ViewEntry::make('whatsapp_actions_panel')
                            ->hiddenLabel()
                            ->view('filament.infolists.whatsapp-actions-panel')
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Short Summary (বাংলা)')
                    ->description('Quick one-glance order summary with 1-click copy')
                    ->collapsible()
                    ->schema([
                        Infolists\Components\ViewEntry::make('short_summary')
                            ->hiddenLabel()
                            ->view('filament.infolists.order-short-summary')
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Polish, Quality Check & Customer Confirmation')
                    ->description('Showroom finishing check, Camera/Gallery customer confirmation & delivery readiness')
                    ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)
                        && ($record->internal_status === OrderStatus::PolishRunning
                            || $record->showroom_qc_verified_at !== null
                            || $record->customer_confirmation_sent_at !== null))
                    ->schema([
                        Infolists\Components\ViewEntry::make('polish_confirmation_panel')
                            ->hiddenLabel()
                            ->view('filament.infolists.polish-confirmation-panel')
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Factory Stop-Work / Cancellation Alert')
                    ->visible(fn (Order $record): bool => $record->internal_status === OrderStatus::Cancelled)
                    ->schema([
                        Infolists\Components\TextEntry::make('cancellation_reason')
                            ->label('Cancellation Reason')
                            ->color('danger'),
                        Infolists\Components\TextEntry::make('stop_work_acknowledged_at')
                            ->label('Factory Acknowledged')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder('Pending Acknowledgment'),
                    ]),

                Infolists\Components\Section::make('Customer & Delivery')
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        Infolists\Components\TextEntry::make('customer.customer_code')->label('Customer ID'),
                        Infolists\Components\TextEntry::make('customer.full_name')->label('Name'),
                        Infolists\Components\TextEntry::make('customer.primary_phone')
                            ->label('Phone / WhatsApp')
                            ->icon('heroicon-o-chat-bubble-left-right')
                            ->color('success')
                            ->url(fn (Order $record): ?string => WhatsappLink::buildUrl($record->customer?->primary_phone), shouldOpenInNewTab: true),
                        Infolists\Components\TextEntry::make('customer.alt_phone')->label('Secondary Phone')->placeholder('—'),
                        Infolists\Components\TextEntry::make('customer.email')->label('Email')->placeholder('—'),
                        Infolists\Components\TextEntry::make('delivery_location')
                            ->label('Delivery Location')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Items')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('items')
                            ->columns(['default' => 2, 'md' => 3, 'lg' => 6])
                            ->schema([
                                Infolists\Components\TextEntry::make('model_code_snapshot')->label('Code'),
                                Infolists\Components\TextEntry::make('model_name_snapshot')->label('Model'),
                                Infolists\Components\TextEntry::make('quantity')->label('Qty'),
                                Infolists\Components\TextEntry::make('unit_price')
                                    ->money('BDT')
                                    ->label('Unit Price')
                                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                                Infolists\Components\TextEntry::make('line_total')
                                    ->money('BDT')
                                    ->label('Total')
                                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                                Infolists\Components\TextEntry::make('wood_type')->label('Wood'),
                                Infolists\Components\TextEntry::make('polish_color')->label('Color / Polish'),
                                Infolists\Components\TextEntry::make('size_display')
                                    ->label('Size')
                                    ->state(fn ($record): string => $record->displaySize() ?: '—'),
                                Infolists\Components\TextEntry::make('color_sample_gallery')
                                    ->label('Color Photo')
                                    ->html()
                                    ->state(fn ($record): ?HtmlString => self::formatItemColorPhotosHtml($record))
                                    ->hidden(fn ($record): bool => self::formatItemColorPhotosHtml($record) === null)
                                    ->columnSpan(['default' => 'full', 'lg' => 3]),
                                Infolists\Components\TextEntry::make('custom_notes')->label('Notes')->columnSpan(['default' => 'full', 'lg' => 3]),
                            ]),
                    ]),

                Infolists\Components\Section::make('Financial Summary')
                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager))
                    ->columns(['default' => 2, 'md' => 4])
                    ->schema([
                        Infolists\Components\TextEntry::make('sub_total')->money('BDT'),
                        Infolists\Components\TextEntry::make('discount')->money('BDT'),
                        Infolists\Components\TextEntry::make('delivery_charge')->money('BDT'),
                        Infolists\Components\TextEntry::make('grand_total')->money('BDT')->weight('bold'),
                        Infolists\Components\TextEntry::make('advance_paid')->money('BDT'),
                        Infolists\Components\TextEntry::make('total_paid')->money('BDT'),
                        Infolists\Components\TextEntry::make('due_amount')->money('BDT')->weight('bold'),
                    ]),

                Infolists\Components\Section::make('History, Ledger & Attachments')
                    ->description('Loaded on demand when you tap a tab')
                    ->schema([
                        Infolists\Components\ViewEntry::make('lazy_detail_tabs')
                            ->hiddenLabel()
                            ->view('filament.infolists.order-lazy-tabs')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'view' => Pages\ViewOrder::route('/{record}'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }

    public static function unitPriceHelperHtml(mixed $productId, mixed $enteredPrice): ?HtmlString
    {
        if (auth()->user()?->isRole(UserRole::FactoryManager)) {
            return null;
        }

        if (! filled($productId)) {
            return null;
        }

        $product = CatalogCacheService::allProductsCompact()->firstWhere('id', (int) $productId)
            ?? ProductCatalog::query()->find((int) $productId);

        if (! $product || (float) $product->standard_price <= 0) {
            return null;
        }

        $catPrice = (float) $product->standard_price;
        $catFmt = str_replace('৳ ', '৳', ErpMoney::format($catPrice));
        $html = '<span style="color:#6b7280;font-size:0.76rem;">Catalog price: '.e($catFmt).'</span>';

        if (is_numeric($enteredPrice) && (float) $enteredPrice > 0) {
            $entered = (float) $enteredPrice;
            if ($entered < ($catPrice * 0.5) || $entered > ($catPrice * 2.0)) {
                $html .= '<br><span style="color:#b45309;font-weight:600;font-size:0.76rem;">⚠️ Price looks unusual (catalog '.e($catFmt).') — please check.</span>';
            }
        }

        return new HtmlString($html);
    }

    private static function computeSubTotal(array $items): float
    {
        $total = 0.0;
        foreach ($items as $item) {
            $qty = (int) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? 0);
            $total += ($qty * $price);
        }

        return $total;
    }

    private static function computeGrandTotal(Get $get): float
    {
        $sub = self::computeSubTotal($get('items') ?? []);
        $discount = (float) ($get('discount') ?? 0);
        $mattress = (float) ($get('mattress_price') ?? 0);
        $delivery = (float) ($get('delivery_charge') ?? 0);

        return max(0, $sub - $discount + $mattress + $delivery);
    }

    private static function formatModelDisplayName(?string $code, ?string $name): string
    {
        $c = trim((string) $code);
        $n = trim((string) $name);

        if ($c === '') {
            return $n;
        }

        if ($n === '' || mb_strtolower($c) === mb_strtolower($n)) {
            return $c;
        }

        return "{$c} — {$n}";
    }

    private static function formatProductOptionHtml(ProductCatalog $p): string
    {
        $code = e(trim((string) $p->model_code));
        $name = e(trim((string) $p->model_name));
        $sameName = $name === '' || mb_strtolower(trim((string) $p->model_code)) === mb_strtolower(trim((string) $p->model_name));
        $price = number_format((float) $p->standard_price, 2);

        $imgTag = '';
        if ($p->thumbnail_url) {
            $clean = ltrim($p->thumbnail_url, '/');
            $thumbPath = ImageOptimizationService::thumbnailPathFor($clean);
            $url = e('/storage/'.(Storage::disk('public')->exists($thumbPath) ? $thumbPath : $clean));
            $imgTag = "<img src=\"{$url}\" alt=\"{$code}\" width=\"28\" height=\"28\" loading=\"lazy\" style=\"width:28px;height:28px;object-fit:cover;border-radius:4px;border:1px solid #e7e5e4;flex-shrink:0;\">";
        }

        $titleHtml = $sameName ? "<strong>{$code}</strong>" : "<strong>{$code}</strong> — {$name}";

        return "<div style=\"display:flex;align-items:center;gap:8px;\">{$imgTag}<span>{$titleHtml} <span style=\"color:#78716c;\">(BDT {$price})</span></span></div>";
    }

    private static function formatProductPreviewCardHtml(ProductCatalog $p): string
    {
        $code = e($p->model_code);
        $displayName = e(self::formatModelDisplayName($p->model_code, $p->model_name));
        $cat = e($p->category);
        $price = number_format((float) $p->standard_price, 2);

        $imgBlock = '';
        if ($p->thumbnail_url) {
            $clean = ltrim($p->thumbnail_url, '/');
            $thumbPath = ImageOptimizationService::thumbnailPathFor($clean);
            $url = e('/storage/'.(Storage::disk('public')->exists($thumbPath) ? $thumbPath : $clean));
            $imgBlock = "<img src=\"{$url}\" alt=\"{$code}\" width=\"64\" height=\"64\" loading=\"lazy\" style=\"width:64px;height:64px;object-fit:cover;border-radius:8px;border:1px solid #e7e5e4;flex-shrink:0;\">";
        }

        return "<div style=\"display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid #e7e5e4;border-radius:10px;background:#fafaf9;\">{$imgBlock}<div><div style=\"font-weight:600;font-size:13px;\">{$displayName}</div><div style=\"font-size:12px;color:#57534e;margin-top:2px;\">{$cat} &middot; Standard Price: <strong>BDT {$price}</strong></div></div></div>";
    }

    private static function formatItemColorPhotosHtml(OrderItem $item): ?HtmlString
    {
        $photos = $item->attachments
            ->where('attachment_type', AttachmentType::ColorSamplePhoto)
            ->values();

        if ($photos->isEmpty()) {
            return null;
        }

        $colorLabel = filled($item->polish_color)
            ? (string) $item->polish_color
            : ($item->model_code_snapshot ?: 'Color Sample');

        $cards = $photos->map(function ($att, int $index) use ($item, $colorLabel): string {
            $fullUrl = e(route('erp.attachments.show', $att));
            $thumbUrl = e(route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]));
            $alt = e(($item->model_code_snapshot ?: 'Color').' sample '.($index + 1));
            $caption = e($colorLabel);

            return "<a href=\"{$fullUrl}\" target=\"_blank\" rel=\"noopener\" title=\"Open full color photo\" class=\"erp-color-swatch-card\">"
                ."<div class=\"erp-color-swatch-img-wrap\"><img src=\"{$thumbUrl}\" alt=\"{$alt}\" width=\"112\" height=\"92\" loading=\"lazy\"><span class=\"erp-color-swatch-zoom\">View</span></div>"
                ."<div class=\"erp-color-swatch-meta\">{$caption}</div>"
                .'</a>';
        })->implode('');

        return new HtmlString("<div class=\"erp-color-swatch-grid\">{$cards}</div>");
    }
}
