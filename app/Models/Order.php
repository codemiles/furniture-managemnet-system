<?php

namespace App\Models;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Services\ImageOptimizationService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Order extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'invoice_no',
        'revision_no',
        'tracking_token',
        'short_code',
        'customer_id',
        'sales_manager_id',
        'showroom_manager_id',
        'fulfillment_source',
        'sub_total',
        'discount',
        'mattress_price',
        'delivery_charge',
        'is_free_delivery',
        'grand_total',
        'advance_paid',
        'total_paid',
        'due_amount',
        'payment_status',
        'is_payment_verified',
        'order_date',
        'expected_delivery_date',
        'delivery_location',
        'invoice_note',
        'quick_fill_extra_notes',
        'internal_note',
        'internal_voice_note_path',
        'internal_voice_note_mime',
        'internal_voice_note_duration_seconds',
        'internal_status',
        'karigor_name',
        'cancellation_reason',
        'cancelled_from_status',
        'stop_work_acknowledged_at',
        'whatsapp_sent_at',
        'approved_at',
        'factory_understood_at',
        'factory_understood_by_id',
        'production_started_at',
        'production_done_at',
        'factory_qc_verified_at',
        'factory_qc_verified_by_id',
        'factory_qc_photo_path',
        'factory_qc_note',
        'showroom_qc_verified_at',
        'showroom_qc_verified_by_id',
        'customer_confirmation_sent_at',
        'customer_confirmation_sent_by_id',
        'all_paid_invoice_generated_at',
        'delivered_at',
        'deleted_by',
        'delete_reason',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (empty($order->short_code)) {
                $order->short_code = self::generateUniqueShortCode();
            }
        });
    }

    public static function generateUniqueShortCode(int $length = 11): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $max = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }

            if (! self::withTrashed()->where('short_code', $code)->exists()) {
                return $code;
            }
        }

        return substr(bin2hex(random_bytes(8)), 0, 12);
    }

    public function ensureShortCode(): string
    {
        if (! empty($this->short_code)) {
            return (string) $this->short_code;
        }

        $code = self::generateUniqueShortCode();
        $this->forceFill(['short_code' => $code])->save();

        return $code;
    }

    protected function casts(): array
    {
        return [
            'revision_no' => 'integer',
            'fulfillment_source' => FulfillmentSource::class,
            'sub_total' => 'decimal:2',
            'discount' => 'decimal:2',
            'mattress_price' => 'decimal:2',
            'delivery_charge' => 'decimal:2',
            'is_free_delivery' => 'boolean',
            'grand_total' => 'decimal:2',
            'advance_paid' => 'decimal:2',
            'total_paid' => 'decimal:2',
            'due_amount' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'is_payment_verified' => 'boolean',
            'order_date' => 'date',
            'expected_delivery_date' => 'date',
            'internal_status' => OrderStatus::class,
            'whatsapp_sent_at' => 'datetime',
            'approved_at' => 'datetime',
            'factory_understood_at' => 'datetime',
            'production_started_at' => 'datetime',
            'production_done_at' => 'datetime',
            'factory_qc_verified_at' => 'datetime',
            'showroom_qc_verified_at' => 'datetime',
            'customer_confirmation_sent_at' => 'datetime',
            'stop_work_acknowledged_at' => 'datetime',
            'all_paid_invoice_generated_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * Canonical shared Overdue scope (used by Orders list, Overdue page, Dashboard, Reports, and All in Query).
     * Overdue = not deleted, not delivered, not cancelled, and expected_delivery_date < today (Asia/Dhaka).
     * An order due today is NOT overdue.
     */
    public function scopeOverdue(Builder $query, ?string $todayDhaka = null): Builder
    {
        $today = $todayDhaka ?? ErpDate::nowDhaka()->toDateString();

        return $query
            ->whereNull('orders.deleted_at')
            ->whereNotNull('orders.expected_delivery_date')
            ->whereNull('orders.delivered_at')
            ->whereNotIn('orders.internal_status', [
                OrderStatus::Delivered->value,
                OrderStatus::Cancelled->value,
            ])
            ->whereDate('orders.expected_delivery_date', '<', $today);
    }

    /**
     * Canonical Active Orders list scope:
     * Not deleted, not delivered, not cancelled, and NOT overdue (due today or later, or no delivery date).
     */
    public function scopeActiveList(Builder $query, ?string $todayDhaka = null): Builder
    {
        $today = $todayDhaka ?? ErpDate::nowDhaka()->toDateString();

        return $query
            ->whereNull('orders.deleted_at')
            ->whereNull('orders.delivered_at')
            ->whereNotIn('orders.internal_status', [
                OrderStatus::Delivered->value,
                OrderStatus::Cancelled->value,
            ])
            ->where(function (Builder $q) use ($today): void {
                $q->whereNull('orders.expected_delivery_date')
                    ->orWhereDate('orders.expected_delivery_date', '>=', $today);
            });
    }

    public function isOverdue(?Carbon $nowDhaka = null): bool
    {
        return $this->overdueDaysCount($nowDhaka) > 0;
    }

    public function overdueDaysCount(?Carbon $nowDhaka = null): int
    {
        if ($this->trashed() || ! $this->expected_delivery_date || $this->delivered_at !== null) {
            return 0;
        }

        if (in_array($this->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            return 0;
        }

        $today = ($nowDhaka
            ? $nowDhaka->copy()->timezone(ErpDate::displayTimezone())
            : ErpDate::nowDhaka()
        )->startOfDay();

        $expected = Carbon::parse($this->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();

        return $expected->lt($today) ? (int) $expected->diffInDays($today) : 0;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_manager_id');
    }

    public function showroomManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'showroom_manager_id');
    }

    public function factoryUnderstoodBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'factory_understood_by_id');
    }

    public function factoryQcVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'factory_qc_verified_by_id');
    }

    public function showroomQcVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'showroom_qc_verified_by_id');
    }

    public function customerConfirmationSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_confirmation_sent_by_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(OrderAttachment::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderByDesc('id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(OrderRevision::class)->orderBy('id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(OrderChangeRequest::class)->orderByDesc('id');
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class)->orderBy('paid_at');
    }

    public function deliveryRecord(): HasOne
    {
        return $this->hasOne(DeliveryRecord::class);
    }

    public function servicingTickets(): HasMany
    {
        return $this->hasMany(ServicingTicket::class);
    }

    public function whatsappLogs(): HasMany
    {
        return $this->hasMany(WhatsappLog::class)->orderByDesc('id');
    }

    public function internalNotes(): HasMany
    {
        return $this->hasMany(OrderInternalNote::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function visibleInternalNotes(): HasMany
    {
        return $this->hasMany(OrderInternalNote::class)
            ->whereNull('hidden_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function unreadInternalNotesForCurrentUser(): HasMany
    {
        $userId = auth()->id() ?? 0;

        return $this->hasMany(OrderInternalNote::class)
            ->whereNull('hidden_at')
            ->where('author_id', '!=', $userId)
            ->whereHas('recipients', fn ($q) => $q->where('user_id', $userId)->whereNull('seen_at'));
    }

    public function latestInvoiceAttachment(): ?OrderAttachment
    {
        if ($this->relationLoaded('attachments')) {
            $loaded = $this->attachments
                ->filter(fn (OrderAttachment $attachment): bool => $attachment->attachment_type->isInvoice())
                ->sortByDesc(fn (OrderAttachment $attachment): string => sprintf('%012d-%012d', $attachment->created_at?->timestamp ?? 0, $attachment->id))
                ->first();

            if ($loaded !== null) {
                return $loaded;
            }
        }

        return $this->attachments()
            ->whereIn('attachment_type', [
                AttachmentType::InvoicePdf->value,
                AttachmentType::RevisedInvoicePdf->value,
                AttachmentType::AllPaidInvoicePdf->value,
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    public function displayStatusLabel(): string
    {
        if ($this->internal_status === OrderStatus::OrderApproved && $this->factory_understood_at !== null) {
            return 'Understood (Not Started)';
        }

        return $this->internal_status->label();
    }

    public function currentHandlerLabel(): string
    {
        return match ($this->internal_status) {
            OrderStatus::PendingApproval => 'Showroom',
            OrderStatus::CorrectionNeeded => 'Sales',
            OrderStatus::OrderApproved, OrderStatus::InProduction => 'Factory',
            OrderStatus::ProductionDone,
            OrderStatus::PolishRunning,
            OrderStatus::ReadyToDelivery,
            OrderStatus::ServicingRequired => 'Showroom',
            OrderStatus::Delivered, OrderStatus::Cancelled => 'Completed / Cancelled',
        };
    }

    public function isFreeDelivery(): bool
    {
        return (bool) ($this->is_free_delivery ?? false);
    }

    public function isDeliveryNotDecided(): bool
    {
        return ! $this->isFreeDelivery()
            && bccomp((string) ($this->delivery_charge ?? '0.00'), '0.00', 2) <= 0;
    }

    public function deliveryChargeState(): string
    {
        if ($this->isFreeDelivery()) {
            return 'free';
        }

        return bccomp((string) ($this->delivery_charge ?? '0.00'), '0.00', 2) > 0
            ? 'charged'
            : 'not_decided';
    }

    public function deliveryChargeLabel(bool $forBanglaSummary = false): string
    {
        if ($this->isFreeDelivery()) {
            return 'Free';
        }

        if ($this->isDeliveryNotDecided()) {
            return 'Not decided yet';
        }

        if ($forBanglaSummary) {
            return ltrim(str_replace('৳', '', ErpMoney::format($this->delivery_charge))).' টাকা';
        }

        return ErpMoney::format($this->delivery_charge);
    }

    public function formatShortSummaryText(bool $includeFinancials = true): string
    {
        $this->loadMissing(['customer', 'items', 'paymentTransactions', 'visibleInternalNotes.author', 'visibleInternalNotes.recipients.user']);

        $customer = $this->customer;
        $lines = [];

        $lines[] = 'নাম : '.($customer?->full_name ?: '—');

        $phoneText = $customer?->primary_phone ?: '—';
        if ($customer?->alt_phone) {
            $phoneText .= ' / '.$customer->alt_phone;
        }
        $lines[] = 'ফোন : '.$phoneText;

        $legacyAddress = collect([
            $customer?->street_address,
            $customer?->area_thana,
            $customer?->district,
        ])->filter()->implode(', ');
        $address = trim((string) ($this->delivery_location ?: $legacyAddress));
        $lines[] = 'ঠিকানা : '.($address !== '' ? $address : '—');

        foreach ($this->items as $item) {
            $lines[] = '';
            $modelText = trim((string) $item->model_code_snapshot);
            if ($modelText === '') {
                $modelText = trim((string) $item->model_name_snapshot);
            }
            if ((int) $item->quantity > 1) {
                $modelText .= ' × '.(int) $item->quantity;
            }

            if ($item->size_type === 'Regular') {
                $sizeText = '৬×৪ ফিট';
            } elseif ($item->size_type === 'Custom') {
                $sizeText = filled($item->custom_size) ? (string) $item->custom_size : 'Custom';
            } else {
                $sizeText = $item->custom_notes ?: '—';
            }

            $lines[] = 'মডেল : '.($modelText !== '' ? $modelText : '—');
            $lines[] = 'কালার : '.($item->polish_color ?: '—');
            $lines[] = 'সাইজ : '.$sizeText;
            $lines[] = 'কাঠ : '.($item->wood_type ?: '—');
            $lines[] = 'পলিশ : হ্যান্ড পলিশ';
            if (filled($item->custom_notes)) {
                $lines[] = 'কাস্টম নোট : '.trim((string) $item->custom_notes);
            }
        }

        if ($includeFinancials) {
            $fmt = static function (string|float|int|null $amount): string {
                return ltrim(str_replace('৳', '', ErpMoney::format($amount)));
            };

            $afterDiscount = bcsub((string) ($this->sub_total ?? '0.00'), (string) ($this->discount ?? '0.00'), 2);
            if (bccomp($afterDiscount, '0.00', 2) < 0) {
                $afterDiscount = '0.00';
            }

            $advanceTx = $this->paymentTransactions
                ->first(fn (PaymentTransaction $tx): bool => $tx->transaction_type === TransactionType::Advance);
            $advanceMethodLabel = $advanceTx?->payment_method?->label();

            $lines[] = '';
            $lines[] = 'প্রাইস : '.$fmt($this->sub_total).' টাকা';
            $lines[] = 'ডিসকাউন্ট : '.$fmt($this->discount).' টাকা';
            $lines[] = 'ডিসকাউন্টের পর : '.$fmt($afterDiscount).' টাকা';
            if (bccomp((string) ($this->mattress_price ?? '0.00'), '0.00', 2) > 0) {
                $lines[] = 'ম্যাট্রেস: '.$fmt($this->mattress_price).' টাকা';
            }
            $lines[] = 'ডেলিভারি চার্জ : '.$this->deliveryChargeLabel(true);
            $lines[] = '-------------------------';
            $lines[] = 'টোটাল : '.$fmt($this->grand_total).' টাকা';
            $lines[] = 'এডভান্স : '.$fmt($this->advance_paid).' টাকা'.($advanceMethodLabel ? " ({$advanceMethodLabel})" : '');

            $extraPaid = bcsub((string) $this->total_paid, (string) $this->advance_paid, 2);
            if (bccomp($extraPaid, '0.00', 2) > 0) {
                $lines[] = 'বাকি পরিশোধ (ডেলিভারিতে) : '.$fmt($extraPaid).' টাকা';
            }

            $lines[] = '-------------------------';
            $lines[] = 'ডেলিভারির পর ডিউ : '.$fmt($this->due_amount).' টাকা';
        }

        if (filled($this->quick_fill_extra_notes)) {
            $lines[] = '';
            $lines[] = 'অতিরিক্ত তথ্য :';
            foreach (preg_split('/\r\n|\r|\n/', trim((string) $this->quick_fill_extra_notes)) ?: [] as $extraLine) {
                $extraLine = trim($extraLine);
                if ($extraLine !== '') {
                    $lines[] = $extraLine;
                }
            }
        }

        $visibleNotes = $this->visibleInternalNotes;
        if ($visibleNotes->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'ইন্টারনাল নোট (Staff only) :';
            foreach ($visibleNotes as $note) {
                $author = $note->author?->name ?: 'Staff';
                $to = $note->sentToLabel();
                $parts = [];
                if (filled($note->body)) {
                    $parts[] = trim((string) $note->body);
                }
                if (filled($note->voice_path)) {
                    $parts[] = '[Voice note]';
                }
                if ($parts !== []) {
                    $lines[] = "• {$author} → {$to}: ".implode(' ', $parts);
                }
            }
        } elseif (filled($this->internal_note)) {
            $lines[] = '';
            $lines[] = 'ইন্টারনাল নোট (Staff only) : '.trim((string) $this->internal_note);
        }

        return implode("\n", $lines);
    }

    /**
     * Collect visual preview cards for Short Summary:
     * - Non-Factory roles: uploaded Color Sample photos (and Reference pics if present).
     * - Factory Manager: uploaded Color Sample / Reference pics if present; falls back
     *   exclusively to ordered Catalog Model image(s) when neither color nor reference pic exists.
     *
     * @return array<int, array{url: string, kind: string, badge: string, badge_class: string, title: string, subtitle: ?string}>
     */
    public function shortSummaryVisualPhotos(bool $isFactoryManager): array
    {
        $this->loadMissing(['items.attachments', 'items.product', 'attachments']);

        $productSamplePhotos = [];
        $colorPhotos = [];
        $referencePhotos = [];
        $modelPhotos = [];
        $seenAttachmentIds = [];
        $seenProductIds = [];

        foreach ($this->items as $item) {
            foreach ($item->attachments as $att) {
                if (in_array($att->id, $seenAttachmentIds, true)) {
                    continue;
                }

                if ($att->attachment_type === AttachmentType::ProductSamplePhoto) {
                    $seenAttachmentIds[] = $att->id;
                    $productSamplePhotos[] = [
                        'url' => route('erp.attachments.show', $att),
                        'thumb_url' => route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]),
                        'kind' => 'product_sample',
                        'badge' => 'Product Sample',
                        'badge_class' => 'erp-summary-photo-badge--model',
                        'title' => $item->model_code_snapshot ?: ($item->model_name_snapshot ?: 'Product Sample'),
                        'subtitle' => filled($item->polish_color) ? (string) $item->polish_color : 'Product Sample',
                    ];
                } elseif ($att->attachment_type === AttachmentType::ColorSamplePhoto) {
                    $seenAttachmentIds[] = $att->id;
                    $colorPhotos[] = [
                        'url' => route('erp.attachments.show', $att),
                        'thumb_url' => route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]),
                        'kind' => 'color',
                        'badge' => 'Color Sample',
                        'badge_class' => 'erp-summary-photo-badge--color',
                        'title' => filled($item->polish_color) ? (string) $item->polish_color : ($item->model_code_snapshot ?: 'Color Sample'),
                        'subtitle' => $item->model_code_snapshot ?: null,
                    ];
                } elseif ($att->attachment_type === AttachmentType::ReferenceDesign) {
                    $seenAttachmentIds[] = $att->id;
                    $referencePhotos[] = [
                        'url' => route('erp.attachments.show', $att),
                        'thumb_url' => route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]),
                        'kind' => 'reference',
                        'badge' => 'Reference Pic',
                        'badge_class' => 'erp-summary-photo-badge--reference',
                        'title' => $item->model_code_snapshot ? "{$item->model_code_snapshot} Reference" : ($att->caption ?: 'Reference Design'),
                        'subtitle' => filled($item->polish_color) ? (string) $item->polish_color : 'Item Reference',
                    ];
                }
            }

            $thumb = trim((string) ($item->product?->thumbnail_url ?? ''));
            if ($thumb !== '' && ! in_array($item->product_id, $seenProductIds, true)) {
                $seenProductIds[] = $item->product_id;
                $cleanThumb = ltrim($thumb, '/');
                $thumbCandidate = ImageOptimizationService::thumbnailPathFor($cleanThumb);
                $publicThumbUrl = Storage::disk('public')->exists($thumbCandidate)
                    ? '/storage/'.$thumbCandidate
                    : '/storage/'.$cleanThumb;

                $modelPhotos[] = [
                    'url' => '/storage/'.$cleanThumb,
                    'thumb_url' => $publicThumbUrl,
                    'kind' => 'model',
                    'badge' => 'Model Image',
                    'badge_class' => 'erp-summary-photo-badge--model',
                    'title' => $item->model_code_snapshot ?: ($item->product?->model_code ?? 'Model'),
                    'subtitle' => $item->model_name_snapshot ?: ($item->product?->model_name ?? null),
                ];
            }
        }

        foreach ($this->attachments as $att) {
            if (in_array($att->id, $seenAttachmentIds, true)) {
                continue;
            }

            if ($att->attachment_type === AttachmentType::ColorSamplePhoto) {
                $seenAttachmentIds[] = $att->id;
                $colorPhotos[] = [
                    'url' => route('erp.attachments.show', $att),
                    'thumb_url' => route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]),
                    'kind' => 'color',
                    'badge' => 'Color Sample',
                    'badge_class' => 'erp-summary-photo-badge--color',
                    'title' => $att->caption ?: 'Color Sample',
                    'subtitle' => $this->invoice_no,
                ];
            } elseif ($att->attachment_type === AttachmentType::ReferenceDesign) {
                $seenAttachmentIds[] = $att->id;
                $referencePhotos[] = [
                    'url' => route('erp.attachments.show', $att),
                    'thumb_url' => route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]),
                    'kind' => 'reference',
                    'badge' => 'Reference Pic',
                    'badge_class' => 'erp-summary-photo-badge--reference',
                    'title' => $att->caption ?: 'Reference Design',
                    'subtitle' => 'Order Reference',
                ];
            }
        }

        if ($isFactoryManager) {
            if ($productSamplePhotos !== [] || $colorPhotos !== [] || $referencePhotos !== []) {
                return array_merge($productSamplePhotos, $colorPhotos, $referencePhotos);
            }

            return $modelPhotos;
        }

        return array_merge($productSamplePhotos, $colorPhotos, $referencePhotos);
    }
}
