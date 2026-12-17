<?php

namespace App\Filament\Resources;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ServicingTicketStatus;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Rules\BangladeshPhoneRule;
use App\Services\ActivityLogger;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Services\OrderWorkflowService;
use App\Services\SequenceService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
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
        ]);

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
            ->schema([
                Forms\Components\Section::make('Customer & Fulfillment')
                    ->columns(['default' => 1, 'lg' => 3])
                    ->schema([
                        Forms\Components\Select::make('customer_id')
                            ->label('Customer (Search by Name, Phone, or ID)')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(function (string $search): array {
                                return Customer::query()
                                    ->where('full_name', 'like', "%{$search}%")
                                    ->orWhere('primary_phone', 'like', "%{$search}%")
                                    ->orWhere('customer_code', 'like', "%{$search}%")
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
                                    ->placeholder('01XXXXXXXXX')
                                    ->required()
                                    ->maxLength(11)
                                    ->unique('customers', 'primary_phone')
                                    ->rules([new BangladeshPhoneRule]),
                                Forms\Components\TextInput::make('alt_phone')
                                    ->label('Secondary Phone (Optional)')
                                    ->placeholder('01XXXXXXXXX')
                                    ->maxLength(11)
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

                        Forms\Components\DatePicker::make('expected_delivery_date')
                            ->label('Expected Delivery Date')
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
                    ]),

                Forms\Components\Section::make('Order Items')
                    ->schema([
                        Forms\Components\Repeater::make('items')
                            ->minItems(1)
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Furniture Model')
                                    ->allowHtml()
                                    ->options(fn () => CatalogCacheService::activeProducts()
                                        ->mapWithKeys(fn (ProductCatalog $p) => [
                                            $p->id => self::formatProductOptionHtml($p),
                                        ]))
                                    ->getSearchResultsUsing(function (string $search): array {
                                        return ProductCatalog::query()
                                            ->where('is_active', true)
                                            ->where(function (Builder $q) use ($search): void {
                                                $q->where('model_code', 'like', "%{$search}%")
                                                    ->orWhere('model_name', 'like', "%{$search}%");
                                            })
                                            ->orderBy('model_name')
                                            ->limit(30)
                                            ->get()
                                            ->mapWithKeys(fn (ProductCatalog $p) => [
                                                $p->id => self::formatProductOptionHtml($p),
                                            ])
                                            ->all();
                                    })
                                    ->getOptionLabelUsing(function ($value): ?string {
                                        $p = $value ? ProductCatalog::query()->find($value) : null;

                                        return $p ? self::formatProductOptionHtml($p) : null;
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
                                    ->afterStateUpdated(function ($state, Set $set): void {
                                        if (! $state) {
                                            return;
                                        }
                                        $product = ProductCatalog::query()->find($state);
                                        if ($product) {
                                            $set('unit_price', $product->standard_price);
                                        }
                                    })
                                    ->columnSpan(['default' => 'full', 'lg' => 2]),

                                Forms\Components\TextInput::make('quantity')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->default(1)
                                    ->required()
                                    ->live(onBlur: true),

                                Forms\Components\TextInput::make('unit_price')
                                    ->label('Unit Price (BDT)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->required()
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
                                    ->columnSpan(['default' => 'full', 'sm' => 1, 'lg' => 2]),

                                Forms\Components\FileUpload::make('color_photos')
                                    ->label('Color / Polish Photo (Sample)')
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                    ->multiple()
                                    ->disk('local')
                                    ->directory('order-attachments')
                                    ->visibility('private')
                                    ->maxSize(15360)
                                    ->imageResizeTargetWidth('1600')
                                    ->helperText('Attach color / polish sample photo for this item')
                                    ->columnSpan(['default' => 'full', 'sm' => 1, 'lg' => 2]),

                                Forms\Components\Select::make('wood_type')
                                    ->label('Wood Type')
                                    ->options([
                                        'Shegun' => 'Shegun',
                                        'Meheguni' => 'Meheguni',
                                    ])
                                    ->placeholder('Select wood type')
                                    ->columnSpan(['default' => 'full', 'sm' => 1, 'lg' => 2]),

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
                                    ->columnSpan(['default' => 'full', 'sm' => 1, 'lg' => 2]),

                                Forms\Components\TextInput::make('custom_size')
                                    ->label('Custom Size')
                                    ->placeholder('e.g. 6 x 4 ft')
                                    ->maxLength(150)
                                    ->visible(fn (Get $get): bool => $get('size_type') === 'Custom')
                                    ->required(fn (Get $get): bool => $get('size_type') === 'Custom')
                                    ->columnSpan(['default' => 'full', 'sm' => 1, 'lg' => 2]),

                                Forms\Components\Textarea::make('custom_notes')
                                    ->label('Custom Notes')
                                    ->rows(2)
                                    ->columnSpan(['default' => 'full', 'lg' => 2]),

                                Forms\Components\FileUpload::make('reference_files')
                                    ->label('Item Reference Images')
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                                    ->multiple()
                                    ->disk('local')
                                    ->directory('order-attachments')
                                    ->visibility('private')
                                    ->maxSize(15360)
                                    ->imageResizeTargetWidth('1600')
                                    ->columnSpan(['default' => 'full', 'lg' => 2]),
                            ])
                            ->live(),

                        Forms\Components\FileUpload::make('reference_files')
                            ->label('Order-Level Reference Photos')
                            ->image()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->multiple()
                            ->disk('local')
                            ->directory('order-attachments')
                            ->visibility('private')
                            ->maxSize(15360)
                            ->imageResizeTargetWidth('1600'),
                    ]),

                Forms\Components\Section::make('Pricing & Advance Payment')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Forms\Components\Placeholder::make('sub_total_preview')
                            ->label('Sub-Total (BDT)')
                            ->content(fn (Get $get): string => 'BDT '.number_format(self::computeSubTotal($get('items') ?? []), 2)),

                        Forms\Components\TextInput::make('discount')
                            ->label('Discount (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->live(onBlur: true),

                        Forms\Components\TextInput::make('delivery_charge')
                            ->label('Delivery Charge (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->live(onBlur: true),

                        Forms\Components\Placeholder::make('grand_total_preview')
                            ->label('Grand Total (BDT)')
                            ->content(function (Get $get): string {
                                $grand = self::computeGrandTotal($get);

                                return 'BDT '.number_format($grand, 2);
                            }),

                        Forms\Components\TextInput::make('advance_paid')
                            ->label('Advance Collected (BDT)')
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->default('0.00')
                            ->live(onBlur: true),

                        Forms\Components\Select::make('advance_payment_method')
                            ->label('Advance Payment Method')
                            ->options(collect(PaymentMethod::cases())->mapWithKeys(fn (PaymentMethod $m) => [$m->value => $m->label()]))
                            ->required(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0)
                            ->visible(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0),

                        Forms\Components\TextInput::make('advance_reference_note')
                            ->label('Advance Reference / TrxID (Optional)')
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => (float) ($get('advance_paid') ?? 0) > 0),

                        Forms\Components\Placeholder::make('due_amount_preview')
                            ->label('Remaining Due (BDT)')
                            ->content(function (Get $get): string {
                                $grand = self::computeGrandTotal($get);
                                $advance = (float) ($get('advance_paid') ?? 0);

                                return 'BDT '.number_format(max(0, $grand - $advance), 2);
                            }),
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
                Tables\Columns\TextColumn::make('invoice_no')
                    ->label('Invoice No')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('customer.customer_code')
                    ->label('Cust ID')
                    ->searchable()
                    ->visibleFrom('md')
                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                Tables\Columns\TextColumn::make('customer.full_name')
                    ->label('Customer')
                    ->searchable(),
                Tables\Columns\TextColumn::make('model_name_summary')
                    ->label('Model Name')
                    ->state(fn (Order $record): string => $record->items
                        ->pluck('model_code_snapshot')
                        ->filter()
                        ->implode(', '))
                    ->placeholder('—')
                    ->wrap()
                    ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true),
                Tables\Columns\TextColumn::make('karigor_name')
                    ->label('Karigor Name')
                    ->placeholder('—')
                    ->searchable()
                    ->visibleFrom('md')
                    ->visible(fn (): bool => auth()->user()?->isRole(UserRole::FactoryManager) === true),
                Tables\Columns\TextColumn::make('grand_total')
                    ->label('Grand Total')
                    ->money('BDT')
                    ->sortable()
                    ->visibleFrom('md')
                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
                Tables\Columns\TextColumn::make('due_amount')
                    ->label('Due')
                    ->money('BDT')
                    ->sortable()
                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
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
                Tables\Columns\IconColumn::make('is_payment_verified')
                    ->label('Verified')
                    ->boolean()
                    ->visibleFrom('md')
                    ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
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
                Tables\Columns\TextColumn::make('qc_status')
                    ->label('Quality Check')
                    ->badge()
                    ->state(function (Order $record): ?string {
                        if ($record->showroom_qc_verified_at !== null) {
                            return 'Quality Verified';
                        }
                        if ($record->factory_qc_verified_at !== null) {
                            return 'Quality Verified';
                        }

                        return null;
                    })
                    ->color('success')
                    ->placeholder('Pending')
                    ->visibleFrom('md'),
                Tables\Columns\TextColumn::make('expected_delivery_date')
                    ->label('Delivery Date')
                    ->date('d M Y')
                    ->sortable()
                    ->visibleFrom('md'),
                Tables\Columns\TextColumn::make('delivery_location')
                    ->label('Delivery Location')
                    ->limit(35)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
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
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->using(fn (Order $record): bool => app(OrderWorkflowService::class)->deleteOrderBeforeApproval(auth()->user(), $record)),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Order Overview')
                    ->columns(['default' => 2, 'md' => 4])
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
                            ->label('WhatsApp Sent (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder('Not sent yet')
                            ->visible(fn (): bool => ! auth()->user()?->isRole(UserRole::FactoryManager)),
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
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Infolists\Components\TextEntry::make('customer.customer_code')->label('Customer ID'),
                        Infolists\Components\TextEntry::make('customer.full_name')->label('Name'),
                        Infolists\Components\TextEntry::make('customer.primary_phone')->label('Phone / WhatsApp'),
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

                Infolists\Components\Section::make('Financial Summary & Transactions')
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
                        Infolists\Components\RepeatableEntry::make('paymentTransactions')
                            ->label('Payment Ledger')
                            ->columnSpanFull()
                            ->columns(['default' => 2, 'md' => 4])
                            ->schema([
                                Infolists\Components\TextEntry::make('transaction_type')
                                    ->formatStateUsing(fn (TransactionType $state): string => $state->label()),
                                Infolists\Components\TextEntry::make('payment_method')
                                    ->formatStateUsing(fn (PaymentMethod $state): string => $state->label()),
                                Infolists\Components\TextEntry::make('amount')->money('BDT'),
                                Infolists\Components\TextEntry::make('paid_at')
                                    ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                                    ->dateTime('d M Y, h:i A'),
                            ]),
                    ]),

                Infolists\Components\Section::make('Delivery Record')
                    ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && $record->deliveryRecord !== null)
                    ->columns(['default' => 2, 'md' => 4])
                    ->schema([
                        Infolists\Components\TextEntry::make('deliveryRecord.delivery_method')->label('Method'),
                        Infolists\Components\TextEntry::make('deliveryRecord.driver_name')->label('Driver')->placeholder('—'),
                        Infolists\Components\TextEntry::make('deliveryRecord.vehicle_no')->label('Vehicle')->placeholder('—'),
                        Infolists\Components\TextEntry::make('deliveryRecord.receiver_name')->label('Receiver')->placeholder('—'),
                        Infolists\Components\TextEntry::make('deliveryRecord.due_collected_on_delivery')
                            ->label('Due Collected on Delivery')
                            ->money('BDT'),
                        Infolists\Components\TextEntry::make('deliveryRecord.due_payment_method')->label('Due Method'),
                        Infolists\Components\TextEntry::make('delivered_at')
                            ->label('Delivered At (Dhaka)')
                            ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                            ->dateTime('d M Y, h:i A'),
                        Infolists\Components\TextEntry::make('deliveryRecord.delivery_notes')->label('Notes')->placeholder('—'),
                    ]),

                Infolists\Components\Section::make('Attachments & Reference Files')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('attachments')
                            ->state(function (Order $record) {
                                $items = $record->attachments;
                                if (auth()->user()?->isRole(UserRole::FactoryManager)) {
                                    return $items->reject(fn ($a) => $a->attachment_type->isInvoice())->values();
                                }

                                return $items;
                            })
                            ->columns(3)
                            ->schema([
                                Infolists\Components\TextEntry::make('attachment_type')
                                    ->label('Type')
                                    ->formatStateUsing(fn (AttachmentType $state): string => str($state->value)->replace('_', ' ')->title()->toString()),
                                Infolists\Components\TextEntry::make('file_url')
                                    ->label('File')
                                    ->formatStateUsing(fn (): string => 'Open / Download')
                                    ->url(fn ($record): string => route('erp.attachments.show', $record), shouldOpenInNewTab: true),
                                Infolists\Components\TextEntry::make('created_at')
                                    ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                                    ->dateTime('d M Y, h:i A'),
                            ]),
                    ]),

                Infolists\Components\Section::make('Status Timeline (Append-Only)')
                    ->visible(fn (Order $record): bool => $record->statusHistory->isNotEmpty())
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('statusHistory')
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                Infolists\Components\TextEntry::make('to_status')
                                    ->label('Status')
                                    ->badge()
                                    ->formatStateUsing(fn (string $state): string => OrderStatus::tryFrom($state)?->label() ?? $state),
                                Infolists\Components\TextEntry::make('changedBy.name')->label('By'),
                                Infolists\Components\TextEntry::make('remarks')->label('Remarks')->placeholder('—'),
                                Infolists\Components\TextEntry::make('created_at')
                                    ->label('Time (Dhaka)')
                                    ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                                    ->dateTime('d M Y, h:i A'),
                            ]),
                    ]),

                Infolists\Components\Section::make('Correction & Revision Loop')
                    ->visible(fn (Order $record): bool => $record->revisions->isNotEmpty())
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('revisions')
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                Infolists\Components\TextEntry::make('action_type')
                                    ->badge()
                                    ->formatStateUsing(fn ($state): string => $state->label()),
                                Infolists\Components\TextEntry::make('sender.name')->label('By'),
                                Infolists\Components\TextEntry::make('message')->columnSpan(['default' => 'full', 'lg' => 2]),
                            ]),
                    ]),

                Infolists\Components\Section::make('Post-Approval Change History')
                    ->visible(fn (Order $record): bool => $record->changeRequests->isNotEmpty())
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('changeRequests')
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                Infolists\Components\TextEntry::make('change_reason')->label('Reason'),
                                Infolists\Components\TextEntry::make('change_summary')->label('Summary')->columnSpan(['default' => 'full', 'lg' => 2]),
                                Infolists\Components\TextEntry::make('factory_acknowledged_at')
                                    ->label('Factory Acknowledged')
                                    ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                                    ->dateTime('d M Y, h:i A')
                                    ->placeholder('Pending'),
                            ]),
                    ]),

                Infolists\Components\Section::make('After-Sales Servicing Tickets')
                    ->visible(fn (Order $record): bool => ! auth()->user()?->isRole(UserRole::FactoryManager) && $record->servicingTickets->isNotEmpty())
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('servicingTickets')
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                Infolists\Components\TextEntry::make('status')
                                    ->badge()
                                    ->formatStateUsing(fn ($state): string => $state instanceof ServicingTicketStatus ? $state->label() : (string) $state),
                                Infolists\Components\TextEntry::make('servicing_cost')->money('BDT')->label('Cost'),
                                Infolists\Components\TextEntry::make('issue_details')->label('Issue')->columnSpan(['default' => 'full', 'lg' => 2]),
                            ]),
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
        $delivery = (float) ($get('delivery_charge') ?? 0);

        return max(0, $sub - $discount + $delivery);
    }

    private static function formatProductOptionHtml(ProductCatalog $p): string
    {
        $code = e($p->model_code);
        $name = e($p->model_name);
        $price = number_format((float) $p->standard_price, 2);

        $imgTag = '';
        if ($p->thumbnail_url) {
            $clean = ltrim($p->thumbnail_url, '/');
            $thumbPath = ImageOptimizationService::thumbnailPathFor($clean);
            $url = e('/storage/'.(Storage::disk('public')->exists($thumbPath) ? $thumbPath : $clean));
            $imgTag = "<img src=\"{$url}\" alt=\"{$code}\" width=\"28\" height=\"28\" loading=\"lazy\" style=\"width:28px;height:28px;object-fit:cover;border-radius:4px;border:1px solid #e7e5e4;flex-shrink:0;\">";
        }

        return "<div style=\"display:flex;align-items:center;gap:8px;\">{$imgTag}<span><strong>{$code}</strong> — {$name} <span style=\"color:#78716c;\">(BDT {$price})</span></span></div>";
    }

    private static function formatProductPreviewCardHtml(ProductCatalog $p): string
    {
        $code = e($p->model_code);
        $name = e($p->model_name);
        $cat = e($p->category);
        $price = number_format((float) $p->standard_price, 2);

        $imgBlock = '';
        if ($p->thumbnail_url) {
            $clean = ltrim($p->thumbnail_url, '/');
            $thumbPath = ImageOptimizationService::thumbnailPathFor($clean);
            $url = e('/storage/'.(Storage::disk('public')->exists($thumbPath) ? $thumbPath : $clean));
            $imgBlock = "<img src=\"{$url}\" alt=\"{$code}\" width=\"64\" height=\"64\" loading=\"lazy\" style=\"width:64px;height:64px;object-fit:cover;border-radius:8px;border:1px solid #e7e5e4;flex-shrink:0;\">";
        }

        return "<div style=\"display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid #e7e5e4;border-radius:10px;background:#fafaf9;\">{$imgBlock}<div><div style=\"font-weight:600;font-size:13px;\">{$code} — {$name}</div><div style=\"font-size:12px;color:#57534e;margin-top:2px;\">{$cat} &middot; Standard Price: <strong>BDT {$price}</strong></div></div></div>";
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
