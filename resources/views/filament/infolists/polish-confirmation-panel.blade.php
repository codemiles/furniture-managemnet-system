@php
    /** @var \App\Models\Order $order */
    $order = $record ?? $getRecord();
    $order->loadMissing(['attachments', 'showroomQcVerifiedBy', 'customerConfirmationSentBy']);

    $tz = config('erp.display_timezone', 'Asia/Dhaka');
    $polishedPhotos = $order->attachments
        ->where('attachment_type', \App\Enums\AttachmentType::PolishedConfirmationPhoto)
        ->values();

    $canVerifyQc = \Illuminate\Support\Facades\Gate::allows('verifyShowroomQc', $order);
    $canSendConfirmation = \Illuminate\Support\Facades\Gate::allows('sendCustomerConfirmation', $order);
    $canMarkReady = \Illuminate\Support\Facades\Gate::allows('markReadyToDelivery', $order);
    $canMarkDelivered = \Illuminate\Support\Facades\Gate::allows('markDelivered', $order);

    $waConfirmUrl = app(\App\Services\OrderWorkflowService::class)->buildWhatsappConfirmationUrl($order);
@endphp

<div style="display:flex;flex-direction:column;gap:14px;">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;">
        {{-- 1. Showroom Quality Check Card --}}
        <div style="padding:14px;border-radius:12px;border:1px solid {{ $order->showroom_qc_verified_at ? '#86efac' : '#fde68a' }};background:{{ $order->showroom_qc_verified_at ? '#f0fdf4' : '#fffbeb' }};">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
                <span style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#57534e;">
                    1. Showroom Quality Check
                </span>
                @if ($order->showroom_qc_verified_at)
                    <span style="padding:2px 9px;border-radius:9999px;background:#16a34a;color:#ffffff;font-size:11px;font-weight:700;">
                        Quality Verified
                    </span>
                @else
                    <span style="padding:2px 9px;border-radius:9999px;background:#d97706;color:#ffffff;font-size:11px;font-weight:700;">
                        Pending QC
                    </span>
                @endif
            </div>

            @if ($order->showroom_qc_verified_at)
                <div style="font-size:12px;color:#166534;">
                    Verified {{ $order->showroom_qc_verified_at->timezone($tz)->format('d M Y, h:i A') }}
                    @if ($order->showroomQcVerifiedBy)
                        &middot; {{ $order->showroomQcVerifiedBy->name }}
                    @endif
                </div>
            @else
                <div style="font-size:12px;color:#78350f;margin-bottom:10px;">
                    Inspect polish &amp; finishing before marking Ready to Deliver.
                </div>
                @if ($canVerifyQc)
                    <button
                        type="button"
                        wire:click="mountAction('showroom_quality_check')"
                        style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:9px;border:0;background:#16a34a;color:#ffffff;font-size:12px;font-weight:700;cursor:pointer;"
                    >
                        Verify Quality Check
                    </button>
                @endif
            @endif
        </div>

        {{-- 2. Customer Confirmation via WhatsApp Card --}}
        <div style="padding:14px;border-radius:12px;border:1px solid #e7e5e4;background:#fafaf9;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
                <span style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#57534e;">
                    2. Customer Confirmation
                </span>
                @if ($order->customer_confirmation_sent_at)
                    <span style="padding:2px 9px;border-radius:9999px;background:#0284c7;color:#ffffff;font-size:11px;font-weight:700;">
                        Prepared
                    </span>
                @else
                    <span style="padding:2px 9px;border-radius:9999px;background:#78716c;color:#ffffff;font-size:11px;font-weight:700;">
                        Optional
                    </span>
                @endif
            </div>

            <div style="font-size:12px;color:#57534e;margin-bottom:10px;">
                @if ($order->customer_confirmation_sent_at)
                    Last prepared {{ $order->customer_confirmation_sent_at->timezone($tz)->format('d M Y, h:i A') }}
                    ({{ $polishedPhotos->count() }} {{ $polishedPhotos->count() === 1 ? 'photo' : 'photos' }}).
                @else
                    Take a Camera photo or pick from Gallery &amp; send on WhatsApp to confirm design/finish.
                @endif
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;">
                @if ($canSendConfirmation)
                    <button
                        type="button"
                        wire:click="mountAction('send_customer_confirmation')"
                        style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:9px;border:0;background:#d97706;color:#ffffff;font-size:12px;font-weight:700;cursor:pointer;"
                    >
                        Send Confirmation to Customer
                    </button>
                @endif

                @if ($polishedPhotos->isNotEmpty())
                    @php $lastConfirmOpened = app(\App\Services\WhatsappMessageService::class)->lastOpenedLabel($order, 'polish_confirmation'); @endphp
                    <a
                        href="{{ $waConfirmUrl }}"
                        target="_blank"
                        rel="noopener"
                        style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:9px;border:1px solid #16a34a;background:#ffffff;color:#15803d;font-size:12px;font-weight:700;text-decoration:none;"
                    >
                        Open WhatsApp
                    </a>
                    @if ($lastConfirmOpened)
                        <div style="width:100%;font-size:11px;color:#57534e;">
                            {{ $lastConfirmOpened }}
                        </div>
                    @endif
                @endif
            </div>
        </div>

        {{-- 3. Ready to Deliver / Mark Delivered Card --}}
        <div style="padding:14px;border-radius:12px;border:1px solid #e7e5e4;background:#fafaf9;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
                <span style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#57534e;">
                    3. Delivery Flow
                </span>
                <span style="padding:2px 9px;border-radius:9999px;background:#292524;color:#ffffff;font-size:11px;font-weight:700;">
                    {{ $order->displayStatusLabel() }}
                </span>
            </div>

            <div style="font-size:12px;color:#57534e;margin-bottom:10px;">
                @if ($canMarkReady)
                    Quality verified. Click below to mark order Ready to Deliver.
                @elseif ($canMarkDelivered)
                    Order is Ready to Deliver. Confirm once customer receives it.
                @elseif ($order->internal_status === \App\Enums\OrderStatus::PolishRunning)
                    Complete Showroom Quality Check first to unlock Ready to Deliver.
                @else
                    Delivery stage completed.
                @endif
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;">
                @if ($canMarkReady)
                    <button
                        type="button"
                        wire:click="mountAction('mark_ready')"
                        style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:9px;border:0;background:#0284c7;color:#ffffff;font-size:12px;font-weight:700;cursor:pointer;"
                    >
                        Ready to Deliver
                    </button>
                @endif

                @if ($canMarkDelivered)
                    <button
                        type="button"
                        wire:click="mountAction('mark_delivered')"
                        style="display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:7px 14px;border-radius:9px;border:0;background:#16a34a;color:#ffffff;font-size:12px;font-weight:700;cursor:pointer;"
                    >
                        Mark as Delivered
                    </button>
                @endif
            </div>
        </div>
    </div>

    @if ($polishedPhotos->isNotEmpty())
        <div class="erp-summary-media-panel">
            <div class="erp-summary-media-heading">
                <span>Polished Product Photos (Customer Confirmation)</span>
                <span>{{ $polishedPhotos->count() }} {{ $polishedPhotos->count() === 1 ? 'Photo' : 'Photos' }}</span>
            </div>
            <div class="erp-summary-media-grid">
                @foreach ($polishedPhotos as $idx => $photo)
                    @php
                        $photoUrl = route('erp.attachments.show', $photo);
                        $thumbUrl = route('erp.attachments.show', ['attachment' => $photo, 'thumb' => 1]);
                    @endphp
                    <a
                        href="{{ $photoUrl }}"
                        target="_blank"
                        rel="noopener"
                        class="erp-summary-photo-card"
                    >
                        <div class="erp-summary-photo-thumb">
                            <img src="{{ $thumbUrl }}" alt="Polished photo {{ $idx + 1 }}" width="200" height="150" loading="lazy">
                            <span class="erp-summary-photo-badge erp-summary-photo-badge--reference">Polished #{{ $idx + 1 }}</span>
                        </div>
                        <div class="erp-summary-photo-caption">
                            Tap to view full photo
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</div>
