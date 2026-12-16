@php
    /** @var \App\Models\Order $order */
    $order = $record ?? $getRecord();
    $isFactoryManager = auth()->user()?->isRole(\App\Enums\UserRole::FactoryManager) === true;
    $includeFinancials = ! $isFactoryManager;
    $summaryText = $order->formatShortSummaryText($includeFinancials);
    $visualPhotos = $order->shortSummaryVisualPhotos($isFactoryManager);
    $hasVisualPhotos = count($visualPhotos) > 0;
    $mediaHeading = $isFactoryManager ? 'Production Visual Reference' : 'Color & Visual Reference';
    $canVerifyPayment = \Illuminate\Support\Facades\Gate::allows('verifyPayment', $order)
        && ! $order->is_payment_verified
        && bccomp((string) $order->advance_paid, '0.00', 2) > 0;
    $canApproveOrder = \Illuminate\Support\Facades\Gate::allows('approve', $order);
@endphp

<div
    x-data="{
        copied: false,
        copyText() {
            const text = this.$refs.summarySource.value;
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(() => {
                    this.copied = true;
                    setTimeout(() => this.copied = false, 2000);
                });
            } else {
                this.$refs.summarySource.select();
                document.execCommand('copy');
                this.copied = true;
                setTimeout(() => this.copied = false, 2000);
            }
        }
    }"
    style="position: relative;"
>
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;margin-bottom:10px;gap:10px;">
        <span style="font-size:12px;color:#78716c;">
            {{ $order->invoice_no }} &middot; Quick Bangla Summary
        </span>
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
            <button
                type="button"
                x-on:click="copyText()"
                class="erp-short-summary-copy"
            >
                <span x-show="!copied">Copy Summary</span>
                <span x-show="copied" x-cloak style="color:#059669;">Copied!</span>
            </button>

            @if ($canVerifyPayment)
                <button
                    type="button"
                    wire:click="replaceMountedAction('verify_payment')"
                    style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 13px;border-radius:8px;border:1px solid #0284c7;background:#0284c7;color:#ffffff;font-size:12px;font-weight:600;cursor:pointer;"
                >
                    Verify Payment
                </button>
            @endif

            @if ($canApproveOrder)
                <button
                    type="button"
                    wire:click="replaceMountedAction('approve_order')"
                    style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:8px;border:1px solid #16a34a;background:#16a34a;color:#ffffff;font-size:12px;font-weight:700;cursor:pointer;"
                >
                    Approve Order
                </button>
            @endif
        </div>
    </div>

    <textarea
        x-ref="summarySource"
        readonly
        style="position:absolute;left:-9999px;top:0;opacity:0;"
        aria-hidden="true"
    >{{ $summaryText }}</textarea>

    <div class="erp-summary-layout {{ $hasVisualPhotos ? 'erp-summary-layout--with-media' : '' }}">
        <div class="erp-short-summary-box">{{ $summaryText }}</div>

        @if ($hasVisualPhotos)
            <div class="erp-summary-media-panel">
                <div class="erp-summary-media-heading">
                    <span>{{ $mediaHeading }}</span>
                    <span>{{ count($visualPhotos) }} {{ count($visualPhotos) === 1 ? 'Photo' : 'Photos' }}</span>
                </div>
                <div class="erp-summary-media-grid">
                    @foreach ($visualPhotos as $photo)
                        <a
                            href="{{ $photo['url'] }}"
                            target="_blank"
                            rel="noopener"
                            title="Tap to open full-size image"
                            class="erp-summary-photo-card"
                        >
                            <div class="erp-summary-photo-thumb">
                                <img src="{{ $photo['thumb_url'] ?? $photo['url'] }}" alt="{{ $photo['title'] }}" width="200" height="150" loading="lazy">
                                <span class="erp-summary-photo-badge {{ $photo['badge_class'] }}">{{ $photo['badge'] }}</span>
                            </div>
                            <div class="erp-summary-photo-caption">
                                <div>{{ $photo['title'] }}</div>
                                @if (! empty($photo['subtitle']))
                                    <div class="erp-summary-photo-sub">{{ $photo['subtitle'] }}</div>
                                @endif
                            </div>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>
