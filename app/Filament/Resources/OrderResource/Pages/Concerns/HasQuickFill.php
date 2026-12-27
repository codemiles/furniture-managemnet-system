<?php

namespace App\Filament\Resources\OrderResource\Pages\Concerns;

use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Rules\BangladeshPhoneRule;
use App\Services\ActivityLogger;
use App\Services\QuickFillParser;
use App\Services\SequenceService;
use App\Support\ErpMoney;
use Filament\Actions;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

trait HasQuickFill
{
    public const MAX_QUICK_FILL_PHOTOS = 5;

    public bool $quickFillOpen = false;

    public string $quickFillStep = 'input'; // 'input' | 'preview'

    public string $quickFillRawText = '';

    /** @var TemporaryUploadedFile|null */
    public $quickFillPendingPhoto = null;

    /** @var array<string, TemporaryUploadedFile> */
    public array $quickFillColorPhotos = [];

    /** @var array<string, array{item_index: int, name: string, size_label: string}> */
    public array $quickFillColorPhotoMeta = [];

    public ?string $quickFillPhotoError = null;

    public bool $quickFillHasColorPhoto = false;

    /** @var array<string, mixed>|null */
    public ?array $quickFillParsed = null;

    public bool $quickFillApplied = false;

    /** @var array<int, string> */
    public array $quickFillWarnings = [];

    /** @var array<int, string> */
    public array $quickFillHighlightedFields = [];

    /** @var array<int, string> */
    public array $quickFillCheckFields = [];

    public function canUseQuickFill(): bool
    {
        if (! Gate::allows('create', Order::class)) {
            return false;
        }

        if (isset($this->record) && $this->record instanceof Order && $this->record->exists) {
            return ! $this->record->internal_status->isApprovedOrLater();
        }

        return true;
    }

    protected function makeQuickFillHeaderAction(): Actions\Action
    {
        return Actions\Action::make('quick_fill')
            ->label('⚡ Quick Fill')
            ->color('warning')
            ->extraAttributes(['class' => 'erp-qf-trigger-btn'])
            ->visible(fn (): bool => $this->canUseQuickFill())
            ->action(function (): void {
                $this->openQuickFillModal();
            });
    }

    public function openQuickFillModal(): void
    {
        if (! $this->canUseQuickFill()) {
            return;
        }

        $this->quickFillOpen = true;
        $this->quickFillStep = 'input';
    }

    public function closeQuickFillModal(): void
    {
        $this->quickFillOpen = false;
    }

    public function backToQuickFillInput(): void
    {
        $this->quickFillStep = 'input';
    }

    public function updatedQuickFillPendingPhoto(): void
    {
        if (! $this->canUseQuickFill()) {
            $this->quickFillPendingPhoto = null;

            return;
        }

        $this->quickFillPhotoError = null;
        $file = $this->quickFillPendingPhoto;
        $this->quickFillPendingPhoto = null;

        if (! $file) {
            return;
        }

        if (count($this->quickFillColorPhotos) >= self::MAX_QUICK_FILL_PHOTOS) {
            $this->quickFillPhotoError = 'Maximum '.self::MAX_QUICK_FILL_PHOTOS.' color sample photos allowed.';

            return;
        }

        $validator = validator(
            ['photo' => $file],
            [
                'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:4096'],
            ],
            [
                'photo.max' => 'ছবিটি অনেক বড়, আবার চেষ্টা করুন (সর্বোচ্চ 4 MB)।',
                'photo.image' => 'Only JPG, PNG, WebP, or GIF image files are allowed.',
                'photo.mimes' => 'Only JPG, PNG, WebP, or GIF image files are allowed.',
            ]
        );

        if ($validator->fails()) {
            $this->quickFillPhotoError = (string) $validator->errors()->first('photo');

            return;
        }

        $photoId = (string) Str::uuid();
        $sizeBytes = method_exists($file, 'getSize') ? (int) ($file->getSize() ?: 0) : 0;
        $sizeLabel = $sizeBytes >= 1048576
            ? number_format($sizeBytes / 1048576, 1).' MB'
            : max(1, (int) round($sizeBytes / 1024)).' KB';

        $this->quickFillColorPhotos[$photoId] = $file;
        $this->quickFillColorPhotoMeta[$photoId] = [
            'item_index' => 0,
            'name' => method_exists($file, 'getClientOriginalName')
                ? (string) $file->getClientOriginalName()
                : 'color-sample.jpg',
            'size_label' => $sizeLabel,
        ];

        if ($this->quickFillStep === 'preview' && is_array($this->quickFillParsed)) {
            $this->syncQuickFillColorPhotoPreview();
        }
    }

    public function removeQuickFillPhoto(string $photoId): void
    {
        unset($this->quickFillColorPhotos[$photoId], $this->quickFillColorPhotoMeta[$photoId]);
        $this->quickFillPhotoError = null;

        if ($this->quickFillStep === 'preview' && is_array($this->quickFillParsed)) {
            $this->syncQuickFillColorPhotoPreview();
        }
    }

    public function setQuickFillPhotoItem(string $photoId, int $itemIndex): void
    {
        if (! isset($this->quickFillColorPhotos[$photoId])) {
            return;
        }

        $maxIdx = max(0, count($this->quickFillParsed['items'] ?? []) - 1);
        $clamped = max(0, min($itemIndex, $maxIdx));

        $this->quickFillColorPhotoMeta[$photoId] = [
            'item_index' => $clamped,
            'name' => $this->quickFillColorPhotoMeta[$photoId]['name'] ?? 'color-sample.jpg',
            'size_label' => $this->quickFillColorPhotoMeta[$photoId]['size_label'] ?? '',
        ];

        if ($this->quickFillStep === 'preview' && is_array($this->quickFillParsed)) {
            $this->syncQuickFillColorPhotoPreview();
        }
    }

    public function parseQuickFill(): void
    {
        if (! $this->canUseQuickFill()) {
            return;
        }

        if (trim($this->quickFillRawText) === '') {
            return;
        }

        $this->quickFillPhotoError = null;
        $this->quickFillParsed = app(QuickFillParser::class)->parse($this->quickFillRawText);
        $this->syncQuickFillColorPhotoPreview();
        $this->quickFillStep = 'preview';
    }

    public function pickQuickFillCandidate(int $itemIndex, int $productId): void
    {
        if (! is_array($this->quickFillParsed) || ! isset($this->quickFillParsed['items'][$itemIndex])) {
            return;
        }

        $product = ProductCatalog::query()->where('is_active', true)->find($productId);
        if (! $product) {
            return;
        }

        $item = $this->quickFillParsed['items'][$itemIndex];
        $item['product_id'] = $product->id;
        $item['model_code'] = $product->model_code;
        $item['model_name'] = $product->model_name;
        $item['catalog_price'] = (float) $product->standard_price;
        $item['match_status'] = 'found';
        $item['match_reason'] = 'Selected from suggestions';
        $this->quickFillParsed['items'][$itemIndex] = $item;

        $this->recalculateQuickFillPreviewTotals();
    }

    public function applyQuickFill(): void
    {
        if (! $this->canUseQuickFill() || ! is_array($this->quickFillParsed)) {
            return;
        }

        $parsed = $this->quickFillParsed;
        $highlighted = [];
        $warnings = [];
        $checkFields = [];

        // 1. Customer (existing or new customer fields — NEVER auto-saved)
        $cust = $parsed['customer'] ?? [];
        if (! empty($cust['existing_id'])) {
            $this->data['customer_id'] = (int) $cust['existing_id'];
            $this->data['use_new_customer'] = false;
            $highlighted[] = 'customer_id';
        } elseif (! empty($cust['name']) || ! empty($cust['phone'])) {
            $this->data['customer_id'] = null;
            $this->data['use_new_customer'] = true;
            $this->data['new_customer_full_name'] = (string) ($cust['name'] ?? '');
            $this->data['new_customer_phone'] = (string) ($cust['phone'] ?? ($cust['raw_phone'] ?? ''));
            $this->data['new_customer_street_address'] = (string) ($cust['street_address'] ?? '');
            $this->data['new_customer_area_thana'] = (string) ($cust['area_thana'] ?? '');
            $this->data['new_customer_district'] = (string) ($cust['district'] ?? '');

            foreach (['new_customer_full_name', 'new_customer_phone', 'new_customer_street_address', 'new_customer_area_thana', 'new_customer_district'] as $field) {
                if (filled($this->data[$field] ?? null)) {
                    $highlighted[] = $field;
                }
            }
        }

        // 2. Delivery Location
        if (filled($parsed['delivery_location'] ?? null)) {
            $this->data['delivery_location'] = (string) $parsed['delivery_location'];
            $highlighted[] = 'delivery_location';
        }

        // 3. Order Items (UUID keys matching Filament Repeater)
        $parsedItems = $parsed['items'] ?? [];
        $photosByItem = $this->groupQuickFillPhotosByItem(count($parsedItems));
        $attachedPhotoCount = 0;
        $expiredPhotoCount = 0;

        $persistPhotos = function (array $photoMap) use (&$attachedPhotoCount, &$expiredPhotoCount): array {
            $stored = [];
            foreach ($photoMap as $photoId => $file) {
                if (! $file instanceof TemporaryUploadedFile) {
                    continue;
                }
                if (! $file->exists()) {
                    $expiredPhotoCount++;

                    continue;
                }

                $ext = strtolower(trim((string) ($file->getClientOriginalExtension() ?: 'jpg')));
                if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                    $ext = 'jpg';
                }

                $filename = 'qf-color-'.Str::uuid()->toString().'.'.$ext;
                $path = $file->storeAs('order-attachments', $filename, 'local');
                if ($path) {
                    $stored[(string) $photoId] = $path;
                    $attachedPhotoCount++;
                } else {
                    $expiredPhotoCount++;
                }
            }

            return $stored;
        };

        if (count($parsedItems) > 0) {
            $repeaterItems = [];
            foreach ($parsedItems as $idx => $item) {
                $uuid = (string) Str::uuid();
                $itemPhotos = $persistPhotos($photosByItem[$idx] ?? []);

                $repeaterItems[$uuid] = [
                    'product_id' => $item['product_id'] ? (int) $item['product_id'] : null,
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                    'unit_price' => $item['unit_price'] !== null ? number_format((float) $item['unit_price'], 2, '.', '') : null,
                    'polish_color' => $item['polish_color'] ?? null,
                    'wood_type' => $item['wood_type'] ?? null,
                    'size_type' => $item['size_type'] ?? null,
                    'custom_size' => $item['size_type'] === 'Custom' ? ($item['custom_size'] ?? null) : null,
                    'custom_notes' => null,
                    'product_sample_photos' => [],
                    'color_photos' => $itemPhotos,
                    'reference_files' => [],
                ];
            }
            $this->data['items'] = $repeaterItems;
            $highlighted[] = 'items';
        } elseif (count($this->quickFillColorPhotos) > 0 && is_array($this->data['items'] ?? null) && count($this->data['items']) > 0) {
            $firstKey = array_key_first($this->data['items']);
            if ($firstKey !== null) {
                $existingPhotos = is_array($this->data['items'][$firstKey]['color_photos'] ?? null)
                    ? $this->data['items'][$firstKey]['color_photos']
                    : [];
                $persisted = $persistPhotos($this->quickFillColorPhotos);
                $this->data['items'][$firstKey]['color_photos'] = array_merge($existingPhotos, $persisted);
                if (count($persisted) > 0) {
                    $highlighted[] = 'items';
                }
            }
        }

        $this->quickFillHasColorPhoto = $attachedPhotoCount > 0;
        if ($attachedPhotoCount > 0) {
            $highlighted[] = 'color_photos';
        }
        if ($expiredPhotoCount > 0) {
            $warnings[] = $expiredPhotoCount === 1
                ? '1 colour photo expired before Apply. Please re-attach it below.'
                : "{$expiredPhotoCount} colour photos expired before Apply. Please re-attach them below.";
        }

        // 4. Discount (only when explicitly present in pasted message; otherwise leave empty)
        if (($parsed['discount'] ?? null) !== null && (float) $parsed['discount'] > 0) {
            $this->data['discount'] = number_format((float) $parsed['discount'], 2, '.', '');
            $highlighted[] = 'discount';
        } else {
            $this->data['discount'] = null;
        }

        // 5a. Mattress (optional)
        if (isset($parsed['mattress_price']) && (float) $parsed['mattress_price'] > 0) {
            $this->data['mattress_price'] = number_format((float) $parsed['mattress_price'], 2, '.', '');
            $highlighted[] = 'mattress_price';
        } else {
            $this->data['mattress_price'] = null;
        }

        // 5b. Delivery Charge (3 states: explicit Free -> Free; > 0 -> Charged; 0/00/empty -> Not decided yet)
        if (! empty($parsed['is_free_delivery'])) {
            $this->data['is_free_delivery'] = true;
            $this->data['delivery_charge'] = null;
            $highlighted[] = 'delivery_charge';
        } elseif (isset($parsed['delivery_charge']) && (float) $parsed['delivery_charge'] > 0.0) {
            $this->data['is_free_delivery'] = false;
            $this->data['delivery_charge'] = number_format((float) $parsed['delivery_charge'], 2, '.', '');
            $highlighted[] = 'delivery_charge';
        } else {
            $this->data['is_free_delivery'] = false;
            $this->data['delivery_charge'] = null;
        }

        // 5c. Extra / unmatched Quick Fill lines (saved and shown in Short Summary)
        $unmatched = array_values(array_filter(
            array_map(static fn ($l): string => trim((string) $l), (array) ($parsed['unmatched_lines'] ?? [])),
            static fn (string $l): bool => $l !== ''
        ));
        if ($unmatched !== []) {
            $this->data['quick_fill_extra_notes'] = implode("\n", $unmatched);
            $highlighted[] = 'quick_fill_extra_notes';
        } else {
            $this->data['quick_fill_extra_notes'] = null;
        }

        // 6. Advance & Payment Method
        if (isset($parsed['advance_paid']) && $parsed['advance_paid'] !== null) {
            $this->data['advance_paid'] = number_format((float) $parsed['advance_paid'], 2, '.', '');
            $highlighted[] = 'advance_paid';

            if (filled($parsed['advance_payment_method'] ?? null)) {
                $this->data['advance_payment_method'] = (string) $parsed['advance_payment_method'];
                $highlighted[] = 'advance_payment_method';
            } elseif ((float) $parsed['advance_paid'] > 0) {
                $this->data['advance_payment_method'] = null;
                $warnings[] = 'Please select the Advance Payment Method.';
                $checkFields[] = 'advance_payment_method';
            }
        }

        // 7. Collect check warnings & fields needing review
        foreach (($parsed['preview'] ?? []) as $row) {
            if (($row['status'] ?? '') === 'check') {
                $key = (string) ($row['key'] ?? '');
                if (filled($row['reason'] ?? null)) {
                    if (in_array($key, ['total_check', 'due_check', 'name'], true) || str_contains((string) ($row['reason'] ?? ''), 'higher')) {
                        $warnings[] = (string) $row['reason'];
                    }
                }
                if ($key === 'name') {
                    $checkFields[] = ! empty($cust['existing_id']) ? 'customer_id' : 'new_customer_full_name';
                } elseif ($key === 'phone') {
                    $checkFields[] = 'new_customer_phone';
                } elseif (str_starts_with($key, 'item_')) {
                    $checkFields[] = 'items';
                } elseif (in_array($key, ['total_check', 'due_check'], true)) {
                    $checkFields[] = 'discount';
                }
            }
        }

        $this->quickFillHighlightedFields = array_values(array_unique($highlighted));
        $this->quickFillCheckFields = array_values(array_unique($checkFields));
        $this->quickFillWarnings = array_values(array_unique($warnings));
        $this->quickFillColorPhotos = [];
        $this->quickFillColorPhotoMeta = [];
        $this->quickFillPhotoError = null;
        $this->quickFillApplied = true;
        $this->quickFillOpen = false;

        if ($attachedPhotoCount > 0) {
            $photoLabel = $attachedPhotoCount === 1 ? '1 colour photo' : "{$attachedPhotoCount} colour photos";
            Notification::make()
                ->title("Applied. {$photoLabel} attached.")
                ->success()
                ->send();
        } elseif ($expiredPhotoCount > 0) {
            Notification::make()
                ->title('Quick Fill applied, but the temporary photo expired.')
                ->body('Please re-upload the colour photo in the item section below.')
                ->warning()
                ->send();
        }

        $this->dispatch('erp-quickfill-applied', fields: $this->quickFillHighlightedFields);
    }

    public function dismissQuickFillBanner(): void
    {
        $this->quickFillApplied = false;
        $this->quickFillWarnings = [];
        $this->quickFillHighlightedFields = [];
        $this->quickFillCheckFields = [];
    }

    /**
     * Resolve or create the new customer ONLY when the user explicitly submits the order form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function resolveQuickFillCustomerOnSubmit(array $data): array
    {
        if (filled($data['customer_id'] ?? null) || empty($data['use_new_customer'])) {
            return $data;
        }

        $fullName = trim((string) ($data['new_customer_full_name'] ?? ''));
        $phone = app(QuickFillParser::class)->normalizePhone((string) ($data['new_customer_phone'] ?? ''));

        $validator = validator(
            ['new_customer_full_name' => $fullName, 'new_customer_phone' => $phone],
            [
                'new_customer_full_name' => ['required', 'string', 'max:255'],
                'new_customer_phone' => ['required', new BangladeshPhoneRule],
            ],
            [],
            [
                'new_customer_full_name' => 'customer name',
                'new_customer_phone' => 'customer phone',
            ]
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $existing = Customer::query()->where('primary_phone', $phone)->first();
        if ($existing) {
            $data['customer_id'] = $existing->id;

            return $data;
        }

        Gate::authorize('create', Customer::class);

        $customer = Customer::query()->create([
            'customer_code' => app(SequenceService::class)->nextCustomerCode(),
            'full_name' => $fullName,
            'primary_phone' => $phone,
            'street_address' => filled($data['new_customer_street_address'] ?? null) ? trim((string) $data['new_customer_street_address']) : null,
            'area_thana' => filled($data['new_customer_area_thana'] ?? null) ? trim((string) $data['new_customer_area_thana']) : null,
            'district' => filled($data['new_customer_district'] ?? null) ? trim((string) $data['new_customer_district']) : null,
            'created_by_id' => auth()->id(),
        ]);

        app(ActivityLogger::class)->log(
            'CUSTOMER_CREATED',
            "Created customer [{$customer->customer_code} - {$customer->full_name}] via Quick Fill order submission.",
            auth()->user(),
            'customer',
            $customer->id
        );

        $data['customer_id'] = $customer->id;

        return $data;
    }

    private function recalculateQuickFillPreviewTotals(): void
    {
        if (! is_array($this->quickFillParsed)) {
            return;
        }

        $items = $this->quickFillParsed['items'] ?? [];
        $subTotal = 0.0;
        $allMatched = count($items) > 0;

        // Refresh totals from manual/pasted unit prices only; NEVER overwrite unit_price or auto-calculate discount
        foreach ($items as $idx => $it) {
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $unitPrice = $it['unit_price'] ?? null;
            $catPrice = ($it['catalog_price'] ?? null) !== null && (float) $it['catalog_price'] > 0
                ? (float) $it['catalog_price']
                : null;

            if ($unitPrice !== null && (float) $unitPrice > 0) {
                $subTotal = round($subTotal + ((float) $unitPrice * $qty), 2);
            } else {
                $allMatched = false;
            }
        }

        $this->quickFillParsed['items'] = $items;

        $totalDiscount = (float) ($this->quickFillParsed['discount'] ?? 0.0);
        $mattress = (float) ($this->quickFillParsed['mattress_price'] ?? 0.0);
        $delivery = (float) ($this->quickFillParsed['delivery_charge'] ?? 0.0);
        $advance = (float) ($this->quickFillParsed['advance_paid'] ?? 0.0);
        $calcTotal = $allMatched ? round(max(0.0, $subTotal - $totalDiscount) + $mattress + $delivery, 2) : null;
        $calcDue = $calcTotal !== null ? round(max(0.0, $calcTotal - $advance), 2) : null;

        $pastedTotal = $this->quickFillParsed['checks']['pasted_total'] ?? null;
        $pastedDue = $this->quickFillParsed['checks']['pasted_due'] ?? null;

        // Refresh preview entries for selected item, discount, total & due checks
        foreach ($this->quickFillParsed['preview'] as $pIdx => $row) {
            $key = $row['key'] ?? '';
            if (preg_match('/^item_(\d+)_product$/', $key, $m)) {
                $i = (int) $m[1];
                if (isset($items[$i]) && $items[$i]['product_id']) {
                    $this->quickFillParsed['preview'][$pIdx]['value'] = "{$items[$i]['model_code']} — {$items[$i]['model_name']} (×{$items[$i]['quantity']})";
                    $this->quickFillParsed['preview'][$pIdx]['status'] = $items[$i]['match_status'];
                    $this->quickFillParsed['preview'][$pIdx]['reason'] = $items[$i]['match_reason'];
                }
            } elseif ($key === 'total_check' && $pastedTotal !== null && $calcTotal !== null) {
                $ok = abs($pastedTotal - $calcTotal) < 0.01;
                $this->quickFillParsed['preview'][$pIdx]['status'] = $ok ? 'found' : 'check';
                $this->quickFillParsed['preview'][$pIdx]['reason'] = $ok
                    ? 'Matches calculated '.ErpMoney::format($calcTotal)
                    : 'Pasted total '.ErpMoney::format($pastedTotal).' ≠ calculated '.ErpMoney::format($calcTotal);
            } elseif ($key === 'due_check' && $pastedDue !== null && $calcDue !== null) {
                $ok = abs($pastedDue - $calcDue) < 0.01;
                $this->quickFillParsed['preview'][$pIdx]['status'] = $ok ? 'found' : 'check';
                $this->quickFillParsed['preview'][$pIdx]['reason'] = $ok
                    ? 'Matches calculated '.ErpMoney::format($calcDue)
                    : 'Pasted due '.ErpMoney::format($pastedDue).' ≠ calculated '.ErpMoney::format($calcDue);
            }
        }
    }

    /**
     * Group uploaded Quick Fill color photos by their assigned item index.
     *
     * @return array<int, array<string, TemporaryUploadedFile>>
     */
    protected function groupQuickFillPhotosByItem(int $itemCount): array
    {
        $maxIdx = max(0, $itemCount - 1);
        $grouped = [];

        foreach ($this->quickFillColorPhotos as $photoId => $file) {
            $idx = (int) ($this->quickFillColorPhotoMeta[$photoId]['item_index'] ?? 0);
            $idx = max(0, min($idx, $maxIdx));
            $grouped[$idx][$photoId] = $file;
        }

        return $grouped;
    }

    /**
     * Keep preview rows in sync with uploaded Quick Fill color sample photos.
     * - Attaches photo_ids to existing item_{idx}_color rows.
     * - Adds a check row ("Color photo added, color name not found") when photos exist without color text.
     */
    protected function syncQuickFillColorPhotoPreview(): void
    {
        if (! is_array($this->quickFillParsed)) {
            return;
        }

        $items = $this->quickFillParsed['items'] ?? [];
        $itemCount = count($items);
        $maxIdx = max(0, $itemCount - 1);

        // Clamp stored item_index values to valid items
        foreach ($this->quickFillColorPhotos as $photoId => $_file) {
            $idx = (int) ($this->quickFillColorPhotoMeta[$photoId]['item_index'] ?? 0);
            $this->quickFillColorPhotoMeta[$photoId] = [
                'item_index' => max(0, min($idx, $maxIdx)),
                'name' => $this->quickFillColorPhotoMeta[$photoId]['name'] ?? 'color-sample.jpg',
            ];
        }

        $grouped = $this->groupQuickFillPhotosByItem($itemCount);
        $preview = $this->quickFillParsed['preview'] ?? [];

        // Strip previous synthetic color-photo-only rows and stale photo_ids
        $cleaned = [];
        foreach ($preview as $row) {
            if (! empty($row['synthetic_color_photo'])) {
                continue;
            }
            unset($row['photo_ids']);
            $cleaned[] = $row;
        }

        $handledItems = [];
        foreach ($cleaned as $pIdx => $row) {
            $key = (string) ($row['key'] ?? '');
            if (preg_match('/^item_(\d+)_color$/', $key, $m)) {
                $i = (int) $m[1];
                if (! empty($grouped[$i])) {
                    $cleaned[$pIdx]['photo_ids'] = array_keys($grouped[$i]);
                    $cleaned[$pIdx]['item_index'] = $i;
                    $handledItems[$i] = true;
                }
            }
        }

        // For any item that has photos but NO color text row, add a check row
        foreach ($grouped as $i => $photoMap) {
            if (isset($handledItems[$i]) || count($photoMap) === 0) {
                continue;
            }

            $itemPrefix = $itemCount > 1 ? 'Item '.($i + 1).' ' : '';
            $cleaned[] = [
                'key' => "item_{$i}_color",
                'label' => "{$itemPrefix}Color",
                'value' => null,
                'status' => 'check',
                'reason' => 'Color photo added, color name not found',
                'item_index' => $i,
                'photo_ids' => array_keys($photoMap),
                'synthetic_color_photo' => true,
            ];
        }

        $this->quickFillParsed['preview'] = $cleaned;
    }
}
