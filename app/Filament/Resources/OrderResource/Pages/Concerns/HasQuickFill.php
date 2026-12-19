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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

trait HasQuickFill
{
    public bool $quickFillOpen = false;

    public string $quickFillStep = 'input'; // 'input' | 'preview'

    public string $quickFillRawText = '';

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
            ->visible(fn (): bool => $this->canUseQuickFill())
            ->extraAttributes([
                'type' => 'button',
                'x-on:click.prevent.stop' => "window.dispatchEvent(new CustomEvent('erp-open-quick-fill'))",
            ])
            ->action(function (): void {
                $this->openQuickFillModal();
            });
    }

    #[On('quick-fill-apply')]
    public function onQuickFillApply(array $parsed): void
    {
        if (! $this->canUseQuickFill()) {
            return;
        }

        $this->quickFillParsed = $parsed;
        $this->applyQuickFill();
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

    public function parseQuickFill(): void
    {
        if (! $this->canUseQuickFill()) {
            return;
        }

        if (trim($this->quickFillRawText) === '') {
            return;
        }

        $this->quickFillParsed = app(QuickFillParser::class)->parse($this->quickFillRawText);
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
        if (count($parsedItems) > 0) {
            $repeaterItems = [];
            foreach ($parsedItems as $item) {
                $uuid = (string) Str::uuid();
                $repeaterItems[$uuid] = [
                    'product_id' => $item['product_id'] ? (int) $item['product_id'] : null,
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                    'unit_price' => $item['catalog_price'] !== null ? number_format((float) $item['catalog_price'], 2, '.', '') : null,
                    'polish_color' => $item['polish_color'] ?? null,
                    'wood_type' => $item['wood_type'] ?? null,
                    'size_type' => $item['size_type'] ?? null,
                    'custom_size' => $item['size_type'] === 'Custom' ? ($item['custom_size'] ?? null) : null,
                    'custom_notes' => null,
                    'color_photos' => [],
                    'reference_files' => [],
                ];
            }
            $this->data['items'] = $repeaterItems;
            $highlighted[] = 'items';
        }

        // 4. Discount
        if (($parsed['discount'] ?? 0) > 0) {
            $this->data['discount'] = number_format((float) $parsed['discount'], 2, '.', '');
            $highlighted[] = 'discount';
        } else {
            $this->data['discount'] = '0.00';
        }

        // 5. Delivery Charge
        if (isset($parsed['delivery_charge']) && $parsed['delivery_charge'] !== null) {
            $this->data['delivery_charge'] = number_format((float) $parsed['delivery_charge'], 2, '.', '');
            $highlighted[] = 'delivery_charge';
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
        $this->quickFillApplied = true;
        $this->quickFillOpen = false;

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
        $totalDiscount = 0.0;
        $allMatched = count($items) > 0;

        foreach ($items as $idx => $item) {
            $catPrice = $item['catalog_price'] ?? null;
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $pastedPrice = $item['pasted_price'] ?? null;

            if ($catPrice === null) {
                $allMatched = false;

                continue;
            }

            $subTotal = round($subTotal + ((float) $catPrice * $qty), 2);
            if ($pastedPrice !== null && (float) $pastedPrice < (float) $catPrice) {
                $diff = round(((float) $catPrice - (float) $pastedPrice) * $qty, 2);
                $items[$idx]['item_discount'] = $diff;
                $totalDiscount = round($totalDiscount + $diff, 2);
            } else {
                $items[$idx]['item_discount'] = 0.0;
            }
        }

        $this->quickFillParsed['items'] = $items;
        $this->quickFillParsed['discount'] = $totalDiscount;

        $delivery = (float) ($this->quickFillParsed['delivery_charge'] ?? 0.0);
        $advance = (float) ($this->quickFillParsed['advance_paid'] ?? 0.0);
        $calcTotal = $allMatched ? round(max(0.0, $subTotal - $totalDiscount) + $delivery, 2) : null;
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
}
