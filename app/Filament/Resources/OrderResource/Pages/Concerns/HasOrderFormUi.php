<?php

namespace App\Filament\Resources\OrderResource\Pages\Concerns;

use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Rules\BangladeshPhoneRule;
use App\Services\ActivityLogger;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Services\SequenceService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

trait HasOrderFormUi
{
    use WithFileUploads;

    public string $customerSearch = '';

    public bool $showNewCustomerForm = false;

    public bool $sameAsCustomerAddress = true;

    public string $itemModelSearch = '';

    public ?string $activeItemPickerUuid = null;

    /** @var array<string, bool> */
    public array $collapsedItems = [];

    /** @var array<string, bool> */
    public array $expandedNotes = [];

    /** @var array<string, mixed> */
    public array $quickNewCustomer = [
        'full_name' => '',
        'primary_phone' => '',
        'alt_phone' => '',
        'street_address' => '',
        'area_thana' => '',
        'district' => '',
    ];

    /** @var TemporaryUploadedFile|null */
    public $pendingColorPhoto = null;

    /** @var TemporaryUploadedFile|null */
    public $pendingItemRefPhoto = null;

    /** @var TemporaryUploadedFile|null */
    public $pendingOrderRefPhoto = null;

    public ?string $pendingPhotoItemUuid = null;

    public function getHeading(): string
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function initOrderFormUiDefaults(): void
    {
        if (empty($this->data['items']) || ! is_array($this->data['items'])) {
            $uuid = (string) Str::uuid();
            $this->data['items'] = [
                $uuid => $this->blankItemRow(),
            ];
        }

        if (empty($this->data['fulfillment_source'])) {
            $this->data['fulfillment_source'] = FulfillmentSource::Factory->value;
        }

        // Convert '0.00' defaults to empty string on create so placeholder "0" shows cleanly
        if (! $this->isEditOrderPage()) {
            foreach (['discount', 'delivery_charge', 'advance_paid'] as $moneyKey) {
                $val = $this->data[$moneyKey] ?? null;
                if ($val === '0.00' || $val === 0 || $val === '0') {
                    $this->data[$moneyKey] = '';
                }
            }
        }

        // Determine if delivery_location matches selected customer address
        $selectedCustomer = $this->selectedCustomer;
        if ($selectedCustomer) {
            $custAddr = $this->formatCustomerAddress($selectedCustomer);
            $currentLoc = trim((string) ($this->data['delivery_location'] ?? ''));
            if ($custAddr !== '' && ($currentLoc === '' || $currentLoc === $custAddr)) {
                $this->sameAsCustomerAddress = true;
                $this->data['delivery_location'] = $custAddr;
            } else {
                $this->sameAsCustomerAddress = false;
            }
        } else {
            $this->sameAsCustomerAddress = false;
        }
    }

    public function isEditOrderPage(): bool
    {
        return isset($this->record) && $this->record instanceof Order && $this->record->exists;
    }

    public function getPrimaryButtonLabelProperty(): string
    {
        if ($this->isEditOrderPage()) {
            return 'Save Changes';
        }

        if (auth()->user()?->isRole(UserRole::ShowroomManager)) {
            return 'Create & Approve';
        }

        return 'Create Order';
    }

    public function getOrdersIndexUrlProperty(): string
    {
        return OrderResource::getUrl('index');
    }

    public function getSelectedCustomerProperty(): ?Customer
    {
        $id = $this->data['customer_id'] ?? null;
        if (blank($id)) {
            return null;
        }

        return Customer::query()->find((int) $id);
    }

    /**
     * @return array<int, array{id: int, code: string, name: string, phone: string, area: string}>
     */
    public function getCustomerSearchResultsProperty(): array
    {
        $q = trim($this->customerSearch);

        $query = Customer::query()
            ->select(['id', 'customer_code', 'full_name', 'primary_phone', 'alt_phone', 'street_address', 'area_thana', 'district']);

        if ($q !== '') {
            $query->where(function ($sub) use ($q): void {
                $sub->where('full_name', 'like', "%{$q}%")
                    ->orWhere('primary_phone', 'like', "%{$q}%")
                    ->orWhere('alt_phone', 'like', "%{$q}%")
                    ->orWhere('customer_code', 'like', "%{$q}%");
            })->limit(20);
        } else {
            $query->orderByDesc('id')->limit(15);
        }

        return $query->get()->map(function (Customer $c): array {
            $area = collect([$c->area_thana, $c->district])->filter()->implode(', ');

            return [
                'id' => (int) $c->id,
                'code' => (string) $c->customer_code,
                'name' => (string) $c->full_name,
                'phone' => (string) $c->primary_phone,
                'area' => $area,
            ];
        })->all();
    }

    public function selectCustomer(int $customerId): void
    {
        $customer = Customer::query()->find($customerId);
        if (! $customer) {
            return;
        }

        $this->data['customer_id'] = $customer->id;
        $this->data['use_new_customer'] = false;
        $this->customerSearch = '';
        $this->showNewCustomerForm = false;

        $addr = $this->formatCustomerAddress($customer);
        if ($addr !== '') {
            $this->sameAsCustomerAddress = true;
            $this->data['delivery_location'] = $addr;
        } else {
            $this->sameAsCustomerAddress = false;
        }
    }

    public function clearSelectedCustomer(): void
    {
        $this->data['customer_id'] = null;
        $this->data['use_new_customer'] = false;
        $this->sameAsCustomerAddress = false;
        $this->customerSearch = '';
    }

    public function updatedSameAsCustomerAddress(bool $value): void
    {
        if ($value && $this->selectedCustomer) {
            $addr = $this->formatCustomerAddress($this->selectedCustomer);
            if ($addr !== '') {
                $this->data['delivery_location'] = $addr;
            }
        }
    }

    public function saveQuickNewCustomer(): void
    {
        Gate::authorize('create', Customer::class);

        $phone = preg_replace('/\D+/', '', (string) ($this->quickNewCustomer['primary_phone'] ?? '')) ?? '';
        if (str_starts_with($phone, '880') && strlen($phone) === 13) {
            $phone = substr($phone, 2);
        }
        $this->quickNewCustomer['primary_phone'] = $phone;

        $this->validate([
            'quickNewCustomer.full_name' => ['required', 'string', 'max:255'],
            'quickNewCustomer.primary_phone' => ['required', new BangladeshPhoneRule, 'unique:customers,primary_phone'],
            'quickNewCustomer.alt_phone' => ['nullable', new BangladeshPhoneRule],
            'quickNewCustomer.street_address' => ['nullable', 'string', 'max:255'],
            'quickNewCustomer.area_thana' => ['nullable', 'string', 'max:120'],
            'quickNewCustomer.district' => ['nullable', 'string', 'max:120'],
        ], [], [
            'quickNewCustomer.full_name' => 'name',
            'quickNewCustomer.primary_phone' => 'phone',
        ]);

        $customer = Customer::query()->create([
            'customer_code' => app(SequenceService::class)->nextCustomerCode(),
            'full_name' => trim((string) $this->quickNewCustomer['full_name']),
            'primary_phone' => $phone,
            'alt_phone' => filled($this->quickNewCustomer['alt_phone'] ?? null) ? trim((string) $this->quickNewCustomer['alt_phone']) : null,
            'street_address' => filled($this->quickNewCustomer['street_address'] ?? null) ? trim((string) $this->quickNewCustomer['street_address']) : null,
            'area_thana' => filled($this->quickNewCustomer['area_thana'] ?? null) ? trim((string) $this->quickNewCustomer['area_thana']) : null,
            'district' => filled($this->quickNewCustomer['district'] ?? null) ? trim((string) $this->quickNewCustomer['district']) : null,
            'created_by_id' => auth()->id(),
        ]);

        app(ActivityLogger::class)->log(
            'CUSTOMER_CREATED',
            "Created customer [{$customer->customer_code} - {$customer->full_name}] during order entry.",
            auth()->user(),
            'customer',
            $customer->id
        );

        $this->quickNewCustomer = [
            'full_name' => '',
            'primary_phone' => '',
            'alt_phone' => '',
            'street_address' => '',
            'area_thana' => '',
            'district' => '',
        ];

        $this->selectCustomer($customer->id);

        Notification::make()
            ->title("Customer {$customer->full_name} created")
            ->success()
            ->send();
    }

    public function setFulfillmentSource(string $source): void
    {
        if (! in_array($source, [FulfillmentSource::Factory->value, FulfillmentSource::ShowroomStock->value], true)) {
            return;
        }
        $this->data['fulfillment_source'] = $source;
    }

    public function setDeliveryDateDays(int $days): void
    {
        $date = ErpDate::nowDhaka()->addDays(max(0, $days))->toDateString();
        $this->data['expected_delivery_date'] = $date;
    }

    public function getFormattedDeliveryDateProperty(): ?string
    {
        $raw = trim((string) ($this->data['expected_delivery_date'] ?? ''));
        if ($raw === '') {
            return null;
        }

        try {
            $target = CarbonImmutable::parse($raw, ErpDate::displayTimezone())->startOfDay();
            $today = ErpDate::nowDhaka()->startOfDay();
            $diff = (int) $today->diffInDays($target, false);

            $rel = match (true) {
                $diff === 0 => 'today',
                $diff === 1 => 'tomorrow',
                $diff > 1 => "in {$diff} days",
                $diff === -1 => 'yesterday',
                default => abs($diff).' days ago',
            };

            return $target->format('j M Y')." ({$rel})";
        } catch (\Throwable) {
            return $raw;
        }
    }

    /**
     * Catalog models for the searchable item picker (includes showroom stock count when showroom_stock is selected).
     *
     * @return array<int, array{id: int, code: string, name: string, price: float, price_formatted: string, thumb: ?string, stock: ?int}>
     */
    public function getCatalogSearchOptionsProperty(): array
    {
        $search = mb_strtolower(trim($this->itemModelSearch));
        $isShowroom = ($this->data['fulfillment_source'] ?? '') === FulfillmentSource::ShowroomStock->value;

        $products = CatalogCacheService::activeProducts();

        if ($search !== '') {
            $products = $products->filter(function (ProductCatalog $p) use ($search): bool {
                return str_contains(mb_strtolower((string) $p->model_code), $search)
                    || str_contains(mb_strtolower((string) $p->model_name), $search)
                    || str_contains(mb_strtolower((string) ($p->category ?? '')), $search);
            });
        }

        $products = $products->take(40)->values();

        $stockMap = [];
        if ($isShowroom && $products->isNotEmpty()) {
            $stockMap = ShowroomStock::query()
                ->whereIn('product_id', $products->pluck('id'))
                ->pluck('available_qty', 'product_id')
                ->all();
        }

        return $products->map(function (ProductCatalog $p) use ($isShowroom, $stockMap): array {
            return [
                'id' => (int) $p->id,
                'code' => (string) $p->model_code,
                'name' => (string) $p->model_name,
                'price' => (float) $p->standard_price,
                'price_formatted' => ErpMoney::format($p->standard_price),
                'thumb' => $this->resolveProductThumbUrl($p),
                'stock' => $isShowroom ? (int) ($stockMap[$p->id] ?? 0) : null,
            ];
        })->all();
    }

    public function openItemModelPicker(string $uuid): void
    {
        $this->activeItemPickerUuid = $uuid;
        $this->itemModelSearch = '';
    }

    public function closeItemModelPicker(): void
    {
        $this->activeItemPickerUuid = null;
        $this->itemModelSearch = '';
    }

    public function selectItemModel(string $uuid, int $productId): void
    {
        if (! isset($this->data['items'][$uuid])) {
            return;
        }

        $product = ProductCatalog::query()->where('is_active', true)->find($productId);
        if (! $product) {
            return;
        }

        $this->data['items'][$uuid]['product_id'] = $product->id;
        $this->data['items'][$uuid]['unit_price'] = number_format((float) $product->standard_price, 2, '.', '');
        if (blank($this->data['items'][$uuid]['wood_type'] ?? null) && filled($product->default_wood_type)) {
            $this->data['items'][$uuid]['wood_type'] = $product->default_wood_type;
        }
        if (blank($this->data['items'][$uuid]['polish_color'] ?? null) && filled($product->default_polish_color)) {
            $this->data['items'][$uuid]['polish_color'] = $product->default_polish_color;
        }

        $this->activeItemPickerUuid = null;
        $this->itemModelSearch = '';
    }

    public function addOrderItem(): void
    {
        // Auto-collapse earlier items that already have a model selected
        foreach (($this->data['items'] ?? []) as $existingUuid => $item) {
            if (filled($item['product_id'] ?? null)) {
                $this->collapsedItems[$existingUuid] = true;
            }
        }

        $uuid = (string) Str::uuid();
        $this->data['items'][$uuid] = $this->blankItemRow();
        $this->collapsedItems[$uuid] = false;
    }

    public function removeOrderItem(string $uuid): void
    {
        if (count($this->data['items'] ?? []) <= 1) {
            return;
        }

        unset($this->data['items'][$uuid], $this->collapsedItems[$uuid], $this->expandedNotes[$uuid]);
    }

    public function toggleItemCollapse(string $uuid): void
    {
        $this->collapsedItems[$uuid] = ! ($this->collapsedItems[$uuid] ?? false);
    }

    public function expandItemNotes(string $uuid): void
    {
        $this->expandedNotes[$uuid] = true;
    }

    public function stepItemQuantity(string $uuid, int $delta): void
    {
        if (! isset($this->data['items'][$uuid])) {
            return;
        }

        $current = max(1, (int) ($this->data['items'][$uuid]['quantity'] ?? 1));
        $this->data['items'][$uuid]['quantity'] = max(1, $current + $delta);
    }

    public function setItemWood(string $uuid, string $wood): void
    {
        if (! isset($this->data['items'][$uuid])) {
            return;
        }

        $current = $this->data['items'][$uuid]['wood_type'] ?? null;
        $this->data['items'][$uuid]['wood_type'] = ($current === $wood) ? null : $wood;
    }

    public function setItemSizeType(string $uuid, string $sizeType): void
    {
        if (! isset($this->data['items'][$uuid])) {
            return;
        }

        $this->data['items'][$uuid]['size_type'] = $sizeType;
        if ($sizeType !== 'Custom') {
            $this->data['items'][$uuid]['custom_size'] = null;
        }
    }

    public function setAdvanceMethod(string $method): void
    {
        if (! PaymentMethod::tryFrom($method)) {
            return;
        }

        $this->data['advance_payment_method'] = $method;
    }

    public function updatedPendingColorPhoto(): void
    {
        if (! $this->pendingColorPhoto || ! $this->pendingPhotoItemUuid || ! isset($this->data['items'][$this->pendingPhotoItemUuid])) {
            return;
        }

        $path = $this->storeCompressedAttachment($this->pendingColorPhoto);
        if ($path !== null) {
            $existing = (array) ($this->data['items'][$this->pendingPhotoItemUuid]['color_photos'] ?? []);
            $existing[] = $path;
            $this->data['items'][$this->pendingPhotoItemUuid]['color_photos'] = array_values($existing);
        }

        $this->pendingColorPhoto = null;
    }

    public function updatedPendingItemRefPhoto(): void
    {
        if (! $this->pendingItemRefPhoto || ! $this->pendingPhotoItemUuid || ! isset($this->data['items'][$this->pendingPhotoItemUuid])) {
            return;
        }

        $path = $this->storeCompressedAttachment($this->pendingItemRefPhoto);
        if ($path !== null) {
            $existing = (array) ($this->data['items'][$this->pendingPhotoItemUuid]['reference_files'] ?? []);
            $existing[] = $path;
            $this->data['items'][$this->pendingPhotoItemUuid]['reference_files'] = array_values($existing);
        }

        $this->pendingItemRefPhoto = null;
    }

    public function updatedPendingOrderRefPhoto(): void
    {
        if (! $this->pendingOrderRefPhoto) {
            return;
        }

        $path = $this->storeCompressedAttachment($this->pendingOrderRefPhoto);
        if ($path !== null) {
            $existing = (array) ($this->data['reference_files'] ?? []);
            $existing[] = $path;
            $this->data['reference_files'] = array_values($existing);
        }

        $this->pendingOrderRefPhoto = null;
    }

    public function removeItemPhoto(string $uuid, string $field, int $index): void
    {
        if (! in_array($field, ['color_photos', 'reference_files'], true) || ! isset($this->data['items'][$uuid][$field][$index])) {
            return;
        }

        $photos = array_values((array) $this->data['items'][$uuid][$field]);
        array_splice($photos, $index, 1);
        $this->data['items'][$uuid][$field] = $photos;
    }

    public function removeOrderRefPhoto(int $index): void
    {
        $photos = array_values((array) ($this->data['reference_files'] ?? []));
        if (! isset($photos[$index])) {
            return;
        }

        array_splice($photos, $index, 1);
        $this->data['reference_files'] = $photos;
    }

    /**
     * Live computed totals for the sticky bar & summary panel.
     *
     * @return array{sub_total: float, discount: float, delivery: float, grand_total: float, advance: float, due: float, item_count: int, total_qty: int}
     */
    public function getLiveTotalsProperty(): array
    {
        $items = (array) ($this->data['items'] ?? []);
        $sub = 0.0;
        $totalQty = 0;

        foreach ($items as $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $price = max(0.0, (float) ($item['unit_price'] ?? 0));
            $sub += ($qty * $price);
            $totalQty += $qty;
        }

        $discount = max(0.0, (float) ($this->data['discount'] ?? 0));
        $delivery = max(0.0, (float) ($this->data['delivery_charge'] ?? 0));
        $grand = max(0.0, round($sub - $discount + $delivery, 2));
        $advance = max(0.0, (float) ($this->data['advance_paid'] ?? 0));
        $due = max(0.0, round($grand - $advance, 2));

        return [
            'sub_total' => round($sub, 2),
            'discount' => round($discount, 2),
            'delivery' => round($delivery, 2),
            'grand_total' => $grand,
            'advance' => round($advance, 2),
            'due' => $due,
            'item_count' => count($items),
            'total_qty' => $totalQty,
        ];
    }

    public function submitOrderForm(bool $createAnother = false): void
    {
        // Normalize blank money inputs back to '0.00' before Filament/OrderWorkflowService validation
        foreach (['discount', 'delivery_charge', 'advance_paid'] as $key) {
            if (($this->data[$key] ?? '') === '' || $this->data[$key] === null) {
                $this->data[$key] = '0.00';
            }
        }

        try {
            if ($this->isEditOrderPage()) {
                $this->save();
            } else {
                $this->create(another: $createAnother);
            }
        } catch (ValidationException $e) {
            $this->dispatch('erp-order-validation-failed', count: count($e->errors()));
            throw $e;
        }
    }

    /**
     * @return array{code: string, name: string, price: float, thumb: ?string}|null
     */
    public function itemModelMeta(array $item): ?array
    {
        $productId = $item['product_id'] ?? null;
        if (blank($productId)) {
            return null;
        }

        $product = CatalogCacheService::activeProducts()->firstWhere('id', (int) $productId)
            ?? ProductCatalog::query()->find((int) $productId);

        if (! $product) {
            return null;
        }

        return [
            'code' => (string) $product->model_code,
            'name' => (string) $product->model_name,
            'price' => (float) $product->standard_price,
            'thumb' => $this->resolveProductThumbUrl($product),
        ];
    }

    public function formatMoney(float|int|string|null $amount): string
    {
        return ErpMoney::format($amount);
    }

    public function formatCustomerAddress(Customer $customer): string
    {
        return collect([
            trim((string) ($customer->street_address ?? '')),
            trim((string) ($customer->area_thana ?? '')),
            trim((string) ($customer->district ?? '')),
        ])->filter()->implode(', ');
    }

    private function blankItemRow(): array
    {
        return [
            'product_id' => null,
            'quantity' => 1,
            'unit_price' => '',
            'wood_type' => null,
            'polish_color' => null,
            'size_type' => null,
            'custom_size' => null,
            'custom_notes' => null,
            'color_photos' => [],
            'reference_files' => [],
        ];
    }

    private function resolveProductThumbUrl(ProductCatalog $product): ?string
    {
        $raw = trim((string) ($product->thumbnail_url ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = ltrim($raw, '/');
        $thumb = ImageOptimizationService::thumbnailPathFor($clean);

        return '/storage/'.(Storage::disk('public')->exists($thumb) ? $thumb : $clean);
    }

    private function storeCompressedAttachment(TemporaryUploadedFile $file): ?string
    {
        $this->validate([
            'pendingColorPhoto' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:15360'],
            'pendingItemRefPhoto' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:15360'],
            'pendingOrderRefPhoto' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:15360'],
        ], [
            '*.max' => 'ছবিটি অনেক বড়, আবার চেষ্টা করুন',
        ]);

        $stored = $file->store('order-attachments', 'local');
        if (! $stored) {
            return null;
        }

        $optimized = app(ImageOptimizationService::class)->optimizeDiskImage('local', $stored);

        return $optimized['path'] ?? $stored;
    }
}
