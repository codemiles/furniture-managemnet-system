@php
    /** @var \App\Models\Order $order */
    $order = $this->record;
    $user = auth()->user();
    $isFactory = $user?->isRole(\App\Enums\UserRole::FactoryManager) === true;
    $canSeeMoney = ! $isFactory;
    $customer = $order->customer;

    $primaryAction = $this->getPrimaryAction();
    $moreActions = $this->getMoreMenuActions($primaryAction);
    $steps = $this->getProgressSteps();
    $waRows = $this->getCompactWhatsappRows();
    $infoRows = $this->getOrderInfoRows();
    $countdown = \App\Support\DeliveryCountdown::forOrder($order);
    $statusBadge = \App\Support\OrderStatusPresentation::forOrder($order);

    $isCancelled = $order->internal_status === \App\Enums\OrderStatus::Cancelled;
    $isServicing = $order->internal_status === \App\Enums\OrderStatus::ServicingRequired;
    $isForfeited = $order->payment_status === \App\Enums\PaymentStatus::Forfeited;

    $grandTotal = (float) ($order->grand_total ?? 0);
    $totalPaid = (float) ($order->total_paid ?? 0);
    $dueAmt = (float) ($order->due_amount ?? 0);
    $advancePaid = (float) ($order->advance_paid ?? 0);
    $dueCollected = max(0.0, round($totalPaid - $advancePaid, 2));
    $paidPct = $grandTotal > 0 ? min(100, max(0, (int) round(($totalPaid / $grandTotal) * 100))) : 0;

    $areaParts = array_filter([
        trim((string) ($customer?->area_thana ?? '')),
        trim((string) ($customer?->district ?? '')),
    ], fn (string $v): bool => $v !== '');
    $areaText = implode(', ', $areaParts);

    $fullAddress = trim((string) ($order->delivery_location ?: implode(', ', array_filter([
        trim((string) ($customer?->street_address ?? '')),
        trim((string) ($customer?->area_thana ?? '')),
        trim((string) ($customer?->district ?? '')),
    ], fn (string $v): bool => $v !== ''))));

    $primaryTel = $this->telUrl($customer?->primary_phone);
    $primaryWa = $this->whatsappUrl($customer?->primary_phone);
    $altPhone = trim((string) ($customer?->alt_phone ?? ''));
    $altTel = $altPhone !== '' ? $this->telUrl($altPhone) : null;
    $altWa = $altPhone !== '' ? $this->whatsappUrl($altPhone) : null;

    $summaryText = $order->formatShortSummaryText($canSeeMoney);
    $visualPhotos = $order->shortSummaryVisualPhotos($isFactory);
    $canVerifyInline = \Illuminate\Support\Facades\Gate::allows('verifyPayment', $order)
        && ! $order->is_payment_verified
        && bccomp((string) $order->advance_paid, '0.00', 2) > 0;
    $canApproveInline = \Illuminate\Support\Facades\Gate::allows('approve', $order);
@endphp

<x-filament-panels::page class="erp-order-view-page {{ $primaryAction ? 'has-sticky-primary' : '' }}">
    <div
        class="erp-ov-shell"
        x-data="{ moreOpen: false }"
        x-on:keydown.escape.window="moreOpen = false"
    >
        {{-- Top Bar: Back arrow + Invoice Title + ⋮ More Menu --}}
        <div class="erp-ov-topbar">
            <div class="erp-ov-topbar-left">
                <a href="{{ \App\Filament\Resources\OrderResource::getUrl('index') }}" class="erp-ov-back-btn" aria-label="Back to Orders">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                    </svg>
                </a>
                <h1 class="erp-ov-title">{{ $order->invoice_no }}</h1>
            </div>

            @if (count($moreActions) > 0)
                <div class="erp-ov-more-wrap" x-on:click.outside="moreOpen = false">
                    <button
                        type="button"
                        class="erp-ov-more-btn"
                        x-on:click="moreOpen = !moreOpen"
                        :aria-expanded="moreOpen.toString()"
                        aria-label="More actions"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 12.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5ZM12 18.75a.75.75 0 1 1 0-1.5.75.75 0 0 1 0 1.5Z" />
                        </svg>
                        <span class="erp-ov-more-label">More</span>
                    </button>

                    <div x-show="moreOpen" x-cloak x-transition.opacity.duration.120ms class="erp-ov-dropdown" role="menu">
                        @foreach ($moreActions as $act)
                            @if ($act['type'] === 'url')
                                <a
                                    href="{{ $act['target'] }}"
                                    @if (! empty($act['new_tab'])) target="_blank" rel="noopener noreferrer" @endif
                                    x-on:click="moreOpen = false"
                                    class="erp-ov-dropdown-item"
                                    role="menuitem"
                                >
                                    {{ $act['label'] }}
                                </a>
                            @elseif ($act['type'] === 'wire')
                                <button
                                    type="button"
                                    role="menuitem"
                                    wire:click="{{ $act['target'] }}"
                                    x-on:click="moreOpen = false"
                                    class="erp-ov-dropdown-item {{ ($act['tone'] ?? '') === 'danger' ? 'is-danger' : '' }}"
                                >
                                    {{ $act['label'] }}
                                </button>
                            @else
                                <button
                                    type="button"
                                    role="menuitem"
                                    wire:click="mountAction('{{ $act['target'] }}')"
                                    x-on:click="moreOpen = false"
                                    class="erp-ov-dropdown-item {{ ($act['tone'] ?? '') === 'danger' ? 'is-danger' : '' }}"
                                >
                                    {{ $act['label'] }}
                                </button>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        {{-- 10. Two-Column Desktop Layout (LEFT wider | RIGHT sticky ~340px) --}}
        <div class="erp-ov-grid">
            {{-- LEFT COLUMN --}}
            <div class="erp-ov-left">
                {{-- 1. HERO CARD --}}
                <section class="erp-ov-card erp-ov-hero">
                    <div class="erp-ov-hero-top">
                        <div class="erp-ov-hero-id">
                            <div class="erp-ov-hero-inv-row">
                                <span class="erp-ov-hero-inv">{{ $order->invoice_no }}</span>
                                <span class="erp-ov-status-pill" data-tone="{{ $statusBadge['tone'] }}">
                                    <svg class="erp-status-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">{!! \App\Support\OrderStatusPresentation::svgPath($statusBadge['icon']) !!}</svg>
                                    <span>{{ $statusBadge['label'] }}</span>
                                </span>
                                @if ($canSeeMoney)
                                    <span class="erp-ov-pay-pill" data-tone="{{ $this->paymentTone($order->payment_status) }}">
                                        {{ $order->payment_status->label() }}
                                    </span>
                                @endif
                                @php $ovInvStatus = $this->getInvoiceDeliveryStatus(); @endphp
                                @if ($ovInvStatus)
                                    @if ($ovInvStatus['state'] === 'sent')
                                        <span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:0.74rem;font-weight:700;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;" title="Sent {{ $ovInvStatus['sent_at_dhaka'] ?? '' }}{{ ! empty($ovInvStatus['sent_by']) ? ' by '.$ovInvStatus['sent_by'] : '' }}">
                                            ✓ {{ $ovInvStatus['label'] }}@if (! empty($ovInvStatus['sent_by'])) · {{ $ovInvStatus['sent_by'] }}@endif
                                        </span>
                                    @elseif ($ovInvStatus['state'] === 'needs_update')
                                        <a href="#whatsapp-section" style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:0.74rem;font-weight:700;background:#fff7ed;color:#c2410c;border:1px solid #fdba74;text-decoration:none;">
                                            {{ $ovInvStatus['label'] }}
                                        </a>
                                    @else
                                        <a href="#whatsapp-section" style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:0.74rem;font-weight:700;background:#fffbeb;color:#b45309;border:1px solid #fcd34d;text-decoration:none;">
                                            {{ $ovInvStatus['label'] }}
                                        </a>
                                    @endif
                                @endif
                                @if ($countdown)
                                    <span class="erp-countdown-chip" data-tone="{{ $countdown['tone'] }}">
                                        {{ $countdown['text'] }}
                                    </span>
                                @endif
                                @if ((int) ($order->revision_no ?? 0) > 0)
                                    <span
                                        style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:0.74rem;font-weight:700;background:#f5f5f4;color:#44403c;border:1px solid #d6d3d1;"
                                        title="This approved order was edited {{ $order->revision_no }} {{ $order->revision_no === 1 ? 'time' : 'times' }}"
                                    >
                                        ✎ Edited {{ $order->revision_no }}x
                                    </span>
                                @endif
                                @if ((float) ($order->mattress_price ?? 0) > 0)
                                    <span class="erp-ov-pay-pill" data-tone="amber">
                                        🛏️ Includes mattress
                                    </span>
                                @endif
                            </div>

                            @if ($customer)
                                <div class="erp-ov-hero-cust">
                                    <span class="erp-ov-hero-cust-name">{{ $customer->full_name }}</span>
                                    <span class="erp-ov-hero-cust-sub">
                                        {{ $customer->customer_code }}@if ($areaText !== '') &middot; {{ $areaText }}@endif
                                    </span>
                                </div>
                            @endif
                        </div>

                        @if ($customer && ! $isFactory)
                            <div class="erp-ov-hero-contact">
                                @if ($primaryTel)
                                    <a href="{{ $primaryTel }}" class="erp-ov-icon-btn is-call" title="Call {{ $customer->primary_phone }}" aria-label="Call customer">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                        </svg>
                                    </a>
                                @endif
                                @if ($primaryWa)
                                    <a href="{{ $primaryWa }}" target="_blank" rel="noopener noreferrer" class="erp-ov-icon-btn is-wa" title="WhatsApp {{ $customer->primary_phone }}" aria-label="WhatsApp customer">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
                                        </svg>
                                    </a>
                                @endif
                            </div>
                        @endif
                    </div>

                    {{-- Cancelled or Servicing Alert Banner --}}
                    @if ($isCancelled)
                        <div class="erp-ov-banner is-cancelled">
                            <strong>Cancelled</strong>
                            @if (filled($order->cancellation_reason))
                                <span>&mdash; {{ $order->cancellation_reason }}</span>
                            @endif
                        </div>
                    @elseif ($isServicing)
                        <div class="erp-ov-banner is-servicing">
                            <strong>Servicing in progress</strong>
                        </div>
                    @endif

                    {{-- Money Row + Payment Progress Bar (hidden for Factory Manager) --}}
                    @if ($canSeeMoney)
                        <div class="erp-ov-money-strip">
                            <div class="erp-ov-money-cols">
                                <div class="erp-ov-money-cell">
                                    <span class="erp-ov-money-label">Total</span>
                                    <span class="erp-ov-money-val">{{ $this->formatMoney($grandTotal) }}</span>
                                </div>
                                <div class="erp-ov-money-cell">
                                    <span class="erp-ov-money-label">Paid</span>
                                    <span class="erp-ov-money-val is-paid">{{ $this->formatMoney($totalPaid) }}</span>
                                </div>
                                <div class="erp-ov-money-cell">
                                    <span class="erp-ov-money-label">Due</span>
                                    <span class="erp-ov-money-val {{ $isForfeited ? 'is-muted' : ($dueAmt > 0.009 ? 'is-due' : 'is-paid') }}">
                                        @if ($isForfeited)
                                            Forfeited
                                        @elseif ($dueAmt <= 0.009 && ! $isCancelled)
                                            ৳ 0 &#10003;
                                        @else
                                            {{ $this->formatMoney($dueAmt) }}
                                        @endif
                                    </span>
                                </div>
                            </div>
                            <div class="erp-ov-progress-track" aria-hidden="true">
                                <div class="erp-ov-progress-fill {{ $dueAmt <= 0.009 && ! $isCancelled ? 'is-full' : '' }}" style="width: {{ $paidPct }}%;"></div>
                            </div>
                            @if ((float) ($order->mattress_price ?? 0) > 0)
                                <div style="margin-top:8px;font-size:0.78rem;font-weight:600;color:#57534e;display:flex;justify-content:space-between;align-items:center;">
                                    <span>🛏️ Mattress</span>
                                    <span class="erp-money">{{ str_replace('৳ ', '৳', $this->formatMoney($order->mattress_price)) }}</span>
                                </div>
                            @endif
                        </div>
                    @endif
                </section>

                {{-- 3. ITEMS CARD (Single heading, 56px thumb, spec chips; Factory: no prices, bigger specs & photos) --}}
                <section class="erp-ov-card">
                    <div class="erp-ov-card-head">
                        <h2 class="erp-ov-card-title">Items ({{ $order->items->count() }})</h2>
                    </div>

                    <div class="erp-ov-items-list">
                        @foreach ($order->items as $item)
                            @php
                                $thumb = $this->itemThumbnailUrl($item);
                                $productSampleAtt = $item->attachments->first(fn ($a) => $a->attachment_type->value === 'product_sample_photo');
                                $specs = $this->itemSpecsChips($item);
                                $itemPhotos = $isFactory ? $item->attachments : collect();
                            @endphp
                            <div class="erp-ov-item-row {{ $isFactory ? 'is-factory-item' : '' }}" wire:key="ov-item-{{ $item->id }}">
                                <div class="erp-ov-item-top">
                                    <span class="erp-ov-item-thumb-wrap">
                                        @if ($productSampleAtt)
                                            <a
                                                href="{{ route('erp.attachments.show', $productSampleAtt) }}"
                                                target="_blank"
                                                rel="noopener"
                                                title="Product Sample"
                                                aria-label="Product Sample"
                                                class="erp-ov-item-thumb-link"
                                            >
                                                <img src="{{ $thumb }}" alt="Product Sample" width="56" height="56" loading="lazy" class="erp-ov-item-thumb">
                                            </a>
                                        @elseif ($thumb)
                                            <img src="{{ $thumb }}" alt="{{ $item->model_name_snapshot }}" width="56" height="56" loading="lazy" class="erp-ov-item-thumb">
                                        @else
                                            <span class="erp-ov-item-thumb-placeholder" aria-hidden="true">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 11V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4M3 11h18a1 1 0 0 1 1 1v4a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-4a1 1 0 0 1 1-1Zm2 7v2m14-2v2" />
                                                </svg>
                                            </span>
                                        @endif
                                    </span>

                                    @php
                                        $itemCode = trim((string) ($item->model_code_snapshot ?? ''));
                                        $itemName = trim((string) ($item->model_name_snapshot ?? ''));
                                        $itemTitle = ($itemCode !== '' && $itemName !== '' && mb_strtolower($itemCode) !== mb_strtolower($itemName))
                                            ? "{$itemCode} — {$itemName}"
                                            : ($itemName !== '' ? $itemName : $itemCode);
                                    @endphp
                                    <div class="erp-ov-item-mid">
                                        <div class="erp-ov-item-name">{{ $itemTitle }}</div>
                                        <div class="erp-ov-item-sub">
                                            @if ($canSeeMoney)
                                                {{ (int) $item->quantity }} &times; {{ $this->formatMoney($item->unit_price) }}
                                            @else
                                                Qty {{ (int) $item->quantity }}
                                            @endif
                                        </div>
                                    </div>

                                    @if ($canSeeMoney)
                                        <div class="erp-ov-item-total">{{ $this->formatMoney($item->line_total) }}</div>
                                    @endif
                                </div>

                                @if (count($specs) > 0)
                                    <div class="erp-ov-spec-chips {{ $isFactory ? 'is-large' : '' }}">
                                        @foreach ($specs as $chip)
                                            <span class="erp-ov-spec-chip">{{ $chip }}</span>
                                        @endforeach
                                    </div>
                                @endif

                                @if ($isFactory && $itemPhotos->isNotEmpty())
                                    <div class="erp-ov-factory-photos">
                                        @foreach ($itemPhotos as $att)
                                            <a href="{{ route('erp.attachments.show', $att) }}" target="_blank" rel="noopener" class="erp-ov-factory-photo-link">
                                                <img src="{{ route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]) }}" alt="Reference photo" width="72" height="72" loading="lazy">
                                            </a>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>

                {{-- 3b. INTERNAL NOTES AS STAFF MESSAGES (Staff Only — never customer-facing) --}}
                @php
                    $internalNotesList = $order->visibleInternalNotes;
                    $hasLegacyNote = $internalNotesList->isEmpty() && (filled($order->internal_note) || filled($order->internal_voice_note_path));
                    $legacyVoiceExists = filled($order->internal_voice_note_path) && \Illuminate\Support\Facades\Storage::disk('local')->exists($order->internal_voice_note_path);
                    $legacyVoiceSecs = (int) ($order->internal_voice_note_duration_seconds ?? 0);
                    $legacyVoiceDur = $legacyVoiceSecs > 0 ? sprintf('%d:%02d', intdiv($legacyVoiceSecs, 60), $legacyVoiceSecs % 60) : null;
                    $isSuperAdminViewer = $user?->isRole(\App\Enums\UserRole::SuperAdmin) === true;
                    $eligibleNoteRecipients = $this->getEligibleNoteRecipients();
                    $noteVoiceUploadUrl = route('erp.orders.voice-note-upload');
                @endphp
                <section id="internal-notes" class="erp-ov-card erp-ov-internal-note" aria-label="Internal Notes">
                    <div class="erp-ov-card-head">
                        <h2 class="erp-ov-card-title">Internal Notes ({{ $internalNotesList->count() + ($hasLegacyNote ? 1 : 0) }})</h2>
                        <span class="erp-ov-staff-pill">Staff only</span>
                    </div>

                    {{-- Staff chat composer (Send to + Reply quote + Text + Voice) --}}
                    <div
                        class="erp-inote-composer"
                        x-data="{
                            supported: typeof window !== 'undefined' && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder),
                            recording: false,
                            uploading: false,
                            progress: 0,
                            uploadFailed: false,
                            hasVoice: false,
                            elapsed: 0,
                            timerId: null,
                            watchdogId: null,
                            recorder: null,
                            stream: null,
                            chunks: [],
                            pendingFile: null,
                            localUrl: null,
                            err: '',
                            endpoint: @js($noteVoiceUploadUrl),
                            get durText() {
                                const m = Math.floor(this.elapsed / 60);
                                const s = this.elapsed % 60;
                                return m + ':' + String(s).padStart(2, '0');
                            },
                            startRec() {
                                this.err = '';
                                this.uploadFailed = false;
                                if (!this.supported || this.recording || this.uploading) return;
                                navigator.mediaDevices.getUserMedia({ audio: true }).then((stream) => {
                                    this.stream = stream;
                                    const cands = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'];
                                    const chosen = (window.MediaRecorder && MediaRecorder.isTypeSupported) ? (cands.find((c) => MediaRecorder.isTypeSupported(c)) || '') : '';
                                    this.recorder = chosen ? new MediaRecorder(stream, { mimeType: chosen, audioBitsPerSecond: 32000 }) : new MediaRecorder(stream);
                                    this.chunks = [];
                                    this.elapsed = 0;
                                    this.recorder.ondataavailable = (ev) => { if (ev.data && ev.data.size > 0) this.chunks.push(ev.data); };
                                    this.recorder.onstop = () => {
                                        if (this.stream) { this.stream.getTracks().forEach((t) => t.stop()); this.stream = null; }
                                        clearInterval(this.timerId); this.timerId = null; this.recording = false;
                                        const mime = this.recorder?.mimeType || chosen || 'audio/webm';
                                        const blob = new Blob(this.chunks, { type: mime });
                                        if (!blob.size) { this.err = 'Recording was empty.'; return; }
                                        if (blob.size > 2 * 1024 * 1024) { this.err = 'Voice note must be 2 MB or smaller.'; return; }
                                        if (this.localUrl) URL.revokeObjectURL(this.localUrl);
                                        this.localUrl = URL.createObjectURL(blob);
                                        const ext = mime.includes('mp4') ? 'm4a' : (mime.includes('ogg') ? 'ogg' : 'webm');
                                        this.pendingFile = new File([blob], 'note-voice.' + ext, { type: mime.split(';')[0] });
                                        this.uploadVoice();
                                    };
                                    this.recording = true;
                                    this.recorder.start();
                                    this.timerId = setInterval(() => { this.elapsed++; if (this.elapsed >= 120) this.stopRec(); }, 1000);
                                }).catch(() => { this.err = 'Could not access microphone. You can still type a note.'; });
                            },
                            stopRec() {
                                if (this.recorder && this.recorder.state !== 'inactive') this.recorder.stop();
                            },
                            uploadVoice() {
                                if (!this.pendingFile || this.uploading) return;
                                this.err = ''; this.uploadFailed = false; this.uploading = true; this.progress = 0;
                                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                                const fd = new FormData();
                                fd.append('voice', this.pendingFile);
                                fd.append('duration', String(Math.max(1, this.elapsed)));
                                const xhr = new XMLHttpRequest();
                                xhr.open('POST', this.endpoint, true);
                                xhr.timeout = 30000;
                                xhr.setRequestHeader('Accept', 'application/json');
                                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                                if (csrf) xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
                                xhr.upload.onprogress = (ev) => { if (ev.lengthComputable && ev.total > 0) this.progress = Math.min(99, Math.round((ev.loaded / ev.total) * 100)); };
                                const fail = (m) => { clearTimeout(this.watchdogId); this.uploading = false; this.uploadFailed = true; this.hasVoice = false; this.err = m; };
                                this.watchdogId = setTimeout(() => { try { xhr.abort(); } catch (e) {} fail('Upload timed out after 30s. Tap Try again.'); }, 30500);
                                xhr.ontimeout = () => fail('Upload timed out after 30s. Tap Try again.');
                                xhr.onerror = () => fail('Network error uploading voice. Tap Try again.');
                                xhr.onload = async () => {
                                    clearTimeout(this.watchdogId);
                                    let data = {};
                                    try { data = JSON.parse(xhr.responseText || '{}'); } catch (e) {}
                                    if (xhr.status >= 200 && xhr.status < 300 && data.ok && data.path) {
                                        this.progress = 100;
                                        await $wire.attachNewNoteVoice(data.path, data.mime || 'audio/webm', data.duration || Math.max(1, this.elapsed));
                                        this.uploading = false; this.hasVoice = true; this.uploadFailed = false;
                                    } else {
                                        fail(data.message || 'Voice upload failed. Tap Try again.');
                                    }
                                };
                                xhr.send(fd);
                            },
                            clearVoice() {
                                this.err = ''; this.uploadFailed = false; this.hasVoice = false; this.pendingFile = null;
                                if (this.localUrl) { URL.revokeObjectURL(this.localUrl); this.localUrl = null; }
                                $wire.clearNewNoteVoice();
                            }
                        }"
                    >
                        @if ($this->replyToNoteId)
                            <div class="erp-inote-reply-banner">
                                <div>
                                    <strong>Replying to {{ $this->replyToNoteAuthor }}:</strong>
                                    <span>{{ $this->replyToNotePreview }}</span>
                                </div>
                                <button type="button" wire:click="cancelReplyToNote" class="erp-inote-reply-close" aria-label="Cancel reply">&times;</button>
                            </div>
                        @endif

                        {{-- Send to selector + quick role choices --}}
                        <div class="erp-inote-sendto">
                            <span class="erp-inote-sendto-label">Send to:</span>
                            <button
                                type="button"
                                wire:click="$set('newNoteRecipientScope', 'everyone')"
                                class="erp-inote-scope-btn {{ $this->newNoteRecipientScope === 'everyone' ? 'is-active' : '' }}"
                            >
                                Everyone
                            </button>
                            <button
                                type="button"
                                wire:click="$set('newNoteRecipientScope', 'selected')"
                                class="erp-inote-scope-btn {{ $this->newNoteRecipientScope === 'selected' ? 'is-active' : '' }}"
                            >
                                Selected
                            </button>
                            @if ($order->sales_manager_id && $order->sales_manager_id !== auth()->id())
                                <button type="button" wire:click="selectQuickRecipients('salesperson')" class="erp-inote-quick-btn">+ Salesperson</button>
                            @endif
                            @if (collect($eligibleNoteRecipients)->contains('role_value', \App\Enums\UserRole::FactoryManager->value))
                                <button type="button" wire:click="selectQuickRecipients('factory')" class="erp-inote-quick-btn">+ Factory</button>
                            @endif
                            @if (collect($eligibleNoteRecipients)->contains('role_value', \App\Enums\UserRole::ShowroomManager->value))
                                <button type="button" wire:click="selectQuickRecipients('showroom')" class="erp-inote-quick-btn">+ Showroom</button>
                            @endif
                        </div>

                        @if ($this->newNoteRecipientScope === 'selected' && count($eligibleNoteRecipients) > 0)
                            <div class="erp-inote-recipient-grid">
                                @foreach ($eligibleNoteRecipients as $staffOpt)
                                    <label class="erp-inote-recipient-chip">
                                        <input type="checkbox" wire:model="newNoteRecipientIds" value="{{ $staffOpt['id'] }}">
                                        <span>{{ $staffOpt['name'] }} <small>({{ $staffOpt['role'] }})</small></span>
                                    </label>
                                @endforeach
                            </div>
                        @endif

                        <textarea
                            wire:model="newInternalNoteText"
                            rows="2"
                            placeholder="Write a staff-only message (never shown to customer)..."
                            class="erp-inote-textarea"
                        ></textarea>

                        <div class="erp-inote-composer-bar">
                            <div class="erp-inote-voice-controls">
                                <template x-if="!recording && !uploading && !hasVoice && !uploadFailed">
                                    <button type="button" class="erp-voice-action-btn" @click="startRec()" x-show="supported">
                                        🎙 Record voice
                                    </button>
                                </template>
                                <template x-if="recording">
                                    <span class="erp-voice-active-bar">
                                        <span class="erp-voice-rec-dot"></span>
                                        <span class="erp-voice-timer" x-text="durText + ' / 2:00'"></span>
                                        <button type="button" class="erp-voice-stop-btn" @click="stopRec()">Stop</button>
                                    </span>
                                </template>
                                <template x-if="uploading">
                                    <span class="erp-voice-uploading" x-text="progress > 0 ? ('Uploading... ' + progress + '%') : 'Uploading...'"></span>
                                </template>
                                <template x-if="uploadFailed && pendingFile">
                                    <span style="display:inline-flex;gap:6px;align-items:center;">
                                        <button type="button" class="erp-voice-action-btn" @click="uploadVoice()">Try again</button>
                                        <button type="button" class="erp-voice-action-btn is-danger" @click="clearVoice()">Delete</button>
                                    </span>
                                </template>
                                <template x-if="hasVoice">
                                    <div style="display:flex;flex-direction:column;gap:6px;width:100%;">
                                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                            <span class="erp-voice-ready-badge" x-text="'✓ Recorded (' + durText + ')'"></span>
                                            <button type="button" class="erp-voice-action-btn" @click="clearVoice(); startRec()">Record again</button>
                                            <button type="button" class="erp-voice-action-btn is-danger" @click="clearVoice()">Delete</button>
                                        </div>
                                        <audio x-show="localUrl" controls preload="metadata" :src="localUrl" class="erp-voice-audio"></audio>
                                    </div>
                                </template>
                            </div>

                            <button
                                type="button"
                                wire:click="addInternalNote"
                                x-on:click="hasVoice = false; pendingFile = null; if (localUrl) { URL.revokeObjectURL(localUrl); localUrl = null; }"
                                :disabled="uploading || recording"
                                wire:loading.attr="disabled"
                                class="erp-inote-submit-btn"
                            >
                                Send
                            </button>
                        </div>

                        <p x-show="err" x-cloak x-text="err" class="erp-voice-error"></p>
                        @if (! empty($this->newInternalNoteError))
                            <p class="erp-voice-error">{{ $this->newInternalNoteError }}</p>
                        @endif
                    </div>

                    {{-- Newest-first staff chat thread --}}
                    @if ($internalNotesList->isNotEmpty())
                        <div class="erp-inote-list">
                            @foreach ($internalNotesList as $note)
                                @php
                                    $noteVoiceExists = filled($note->voice_path) && \Illuminate\Support\Facades\Storage::disk('local')->exists($note->voice_path);
                                    $noteDur = (int) ($note->voice_duration_seconds ?? 0);
                                    $noteDurText = $noteDur > 0 ? sprintf('%d:%02d', intdiv($noteDur, 60), $noteDur % 60) : null;
                                    $seenList = $note->recipients
                                        ->filter(fn ($r) => $r->seen_at !== null && $r->user)
                                        ->map(fn ($r) => $r->user->name.' ('.\App\Support\ErpDate::formatDhaka($r->seen_at, 'g:i A').')')
                                        ->values()
                                        ->all();
                                @endphp
                                <div class="erp-inote-item" wire:key="inote-{{ $note->id }}">
                                    <div class="erp-inote-meta">
                                        <div class="erp-inote-author-group">
                                            <strong class="erp-inote-author">{{ $note->author?->name ?: 'Staff' }}</strong>
                                            <span class="erp-inote-role">{{ $note->roleLabel() }}</span>
                                            <span class="erp-inote-time">{{ \App\Support\ErpDate::formatDhaka($note->created_at, 'd M Y, g:i A') }}</span>
                                        </div>
                                        <div style="display:inline-flex;align-items:center;gap:8px;">
                                            <button type="button" wire:click="startReplyToNote({{ $note->id }})" class="erp-inote-reply-btn">
                                                Reply
                                            </button>
                                            @if ($isSuperAdminViewer)
                                                <button
                                                    type="button"
                                                    wire:click="hideInternalNote({{ $note->id }})"
                                                    wire:confirm="Hide this internal message?"
                                                    class="erp-inote-hide-btn"
                                                >
                                                    Hide
                                                </button>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="erp-inote-to-line">To: {{ $note->sentToLabel() }}</div>

                                    @if ($note->parent)
                                        <div class="erp-inote-quote">
                                            <strong>{{ $note->parent->author?->name ?: 'Staff' }}:</strong>
                                            <span>{{ filled($note->parent->body) ? \Illuminate\Support\Str::limit($note->parent->body, 110) : '[Voice note]' }}</span>
                                        </div>
                                    @endif

                                    @if (filled($note->body))
                                        <p class="erp-ov-internal-note-text">{{ $note->body }}</p>
                                    @endif

                                    @if (filled($note->voice_path))
                                        @if ($noteVoiceExists)
                                            <div class="erp-ov-voice-wrap">
                                                <span class="erp-voice-ready-badge">✓ Voice saved</span>
                                                <audio controls preload="metadata" src="{{ route('erp.order-internal-notes.voice', $note) }}" class="erp-voice-audio"></audio>
                                                @if ($noteDurText)
                                                    <span class="erp-voice-dur-badge">{{ $noteDurText }}</span>
                                                @endif
                                            </div>
                                        @else
                                            <p class="erp-ov-voice-missing">Voice note file is no longer available.</p>
                                        @endif
                                    @endif

                                    @php
                                        $likeReactions = $note->reactions->where('reaction', \App\Models\OrderInternalNoteReaction::LIKE);
                                        $dislikeReactions = $note->reactions->where('reaction', \App\Models\OrderInternalNoteReaction::DISLIKE);
                                        $myReaction = $note->reactions->firstWhere('user_id', auth()->id())?->reaction;
                                        $likeNames = $likeReactions->map(fn ($rx) => $rx->user?->name)->filter()->values()->all();
                                        $dislikeNames = $dislikeReactions->map(fn ($rx) => $rx->user?->name)->filter()->values()->all();
                                    @endphp

                                    <div class="erp-inote-reactions-bar">
                                        <div class="erp-inote-reaction-btns">
                                            <button
                                                type="button"
                                                wire:click="toggleInternalNoteReaction({{ $note->id }}, 'like')"
                                                wire:loading.attr="disabled"
                                                wire:target="toggleInternalNoteReaction({{ $note->id }}, 'like')"
                                                class="erp-inote-react-btn {{ $myReaction === 'like' ? 'is-liked' : '' }}"
                                                aria-pressed="{{ $myReaction === 'like' ? 'true' : 'false' }}"
                                                title="Acknowledge / Like"
                                            >
                                                <span aria-hidden="true">👍</span>
                                                <span>Like</span>
                                                @if ($likeReactions->count() > 0)
                                                    <span class="erp-inote-react-count">{{ $likeReactions->count() }}</span>
                                                @endif
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="toggleInternalNoteReaction({{ $note->id }}, 'dislike')"
                                                wire:loading.attr="disabled"
                                                wire:target="toggleInternalNoteReaction({{ $note->id }}, 'dislike')"
                                                class="erp-inote-react-btn {{ $myReaction === 'dislike' ? 'is-disliked' : '' }}"
                                                aria-pressed="{{ $myReaction === 'dislike' ? 'true' : 'false' }}"
                                                title="Disagree / Dislike"
                                            >
                                                <span aria-hidden="true">👎</span>
                                                <span>Dislike</span>
                                                @if ($dislikeReactions->count() > 0)
                                                    <span class="erp-inote-react-count">{{ $dislikeReactions->count() }}</span>
                                                @endif
                                            </button>
                                        </div>

                                        @if (count($likeNames) > 0 || count($dislikeNames) > 0)
                                            <div class="erp-inote-react-who">
                                                @if (count($likeNames) > 0)
                                                    <span class="is-like-names">👍 {{ implode(', ', $likeNames) }}</span>
                                                @endif
                                                @if (count($dislikeNames) > 0)
                                                    <span class="is-dislike-names">👎 {{ implode(', ', $dislikeNames) }}</span>
                                                @endif
                                            </div>
                                        @endif
                                    </div>

                                    @if (count($seenList) > 0)
                                        <div class="erp-inote-seen-line">Seen: {{ implode(', ', $seenList) }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @elseif ($hasLegacyNote)
                        <div class="erp-inote-list">
                            <div class="erp-inote-item">
                                <div class="erp-inote-meta">
                                    <div class="erp-inote-author-group">
                                        <strong class="erp-inote-author">{{ $order->salesManager?->name ?: 'Staff' }}</strong>
                                        <span class="erp-inote-time">{{ \App\Support\ErpDate::formatDhaka($order->created_at, 'd M Y, g:i A') }}</span>
                                    </div>
                                </div>
                                @if (filled($order->internal_note))
                                    <p class="erp-ov-internal-note-text">{{ $order->internal_note }}</p>
                                @endif
                                @if (filled($order->internal_voice_note_path))
                                    @if ($legacyVoiceExists)
                                        <div class="erp-ov-voice-wrap">
                                            <span class="erp-voice-ready-badge">✓ Voice saved</span>
                                            <audio controls preload="metadata" src="{{ route('erp.orders.voice-note', $order) }}" class="erp-voice-audio"></audio>
                                            @if ($legacyVoiceDur)
                                                <span class="erp-voice-dur-badge">{{ $legacyVoiceDur }}</span>
                                            @endif
                                        </div>
                                    @else
                                        <p class="erp-ov-voice-missing">Voice note file is no longer available.</p>
                                    @endif
                                @endif
                            </div>
                        </div>
                    @endif
                </section>

                {{-- 3c. FACTORY QC VERIFICATION (Staff only — never customer-facing) --}}
                @if ($order->factory_qc_verified_at && (filled($order->factory_qc_photo_path) || filled($order->factory_qc_note)))
                    @php
                        $qcAttachment = filled($order->factory_qc_photo_path)
                            ? $order->attachments
                                ->where('attachment_type', \App\Enums\AttachmentType::RawProductionPhoto)
                                ->first(fn ($a) => $a->file_url === $order->factory_qc_photo_path || str_starts_with((string) $a->file_url, pathinfo((string) $order->factory_qc_photo_path, PATHINFO_DIRNAME).'/'.pathinfo((string) $order->factory_qc_photo_path, PATHINFO_FILENAME)))
                            : null;
                    @endphp
                    <section class="erp-ov-card" aria-label="Factory QC Verification">
                        <div class="erp-ov-card-head">
                            <h2 class="erp-ov-card-title">Factory QC Verification</h2>
                            <span class="erp-ord-qc-pill">Quality Verified</span>
                        </div>
                        <div style="font-size:0.78rem;color:#57534e;margin-bottom:8px;">
                            Verified by <strong>{{ $order->factoryQcVerifiedBy?->name ?: 'Factory Manager' }}</strong>
                            &middot; {{ \App\Support\ErpDate::formatDhaka($order->factory_qc_verified_at, 'd M Y, g:i A') }}
                        </div>
                        @if (filled($order->factory_qc_note))
                            <p class="erp-ov-internal-note-text" style="margin:0 0 8px;">{{ $order->factory_qc_note }}</p>
                        @endif
                        @if ($qcAttachment)
                            <div class="erp-ov-factory-photos">
                                <a href="{{ route('erp.attachments.show', $qcAttachment) }}" target="_blank" rel="noopener" class="erp-ov-factory-photo-link" title="Factory QC Photo">
                                    <img src="{{ route('erp.attachments.show', ['attachment' => $qcAttachment, 'thumb' => 1]) }}" alt="Factory QC Photo" width="96" height="96" loading="lazy">
                                </a>
                            </div>
                        @endif
                    </section>
                @endif

                {{-- 4. PAYMENT RECEIPT CARD (hidden for Factory Manager) --}}
                @if ($canSeeMoney)
                    <section class="erp-ov-card">
                        <div class="erp-ov-card-head">
                            <h2 class="erp-ov-card-title">Payment</h2>
                        </div>

                        <div class="erp-ov-receipt">
                            <div class="erp-ov-receipt-row">
                                <span>Subtotal</span>
                                <span>{{ $this->formatMoney($order->sub_total) }}</span>
                            </div>
                            @if ((float) ($order->discount ?? 0) > 0)
                                <div class="erp-ov-receipt-row">
                                    <span>Discount</span>
                                    <span class="is-paid">-{{ $this->formatMoney($order->discount) }}</span>
                                </div>
                            @endif
                            <div class="erp-ov-receipt-row">
                                <span>
                                    Delivery charge
                                    @if ($this->canEditDeliveryChargeAfterApproval())
                                        <button
                                            type="button"
                                            wire:click="openDeliveryChargeModal"
                                            style="margin-left:6px;padding:2px 8px;font-size:0.72rem;font-weight:600;border:1px solid #d6d3d1;border-radius:6px;background:#fafaf9;color:#44403c;cursor:pointer;"
                                        >
                                            Set delivery charge
                                        </button>
                                    @endif
                                </span>
                                <span>{{ $order->deliveryChargeLabel(false) }}</span>
                            </div>

                            <div class="erp-ov-receipt-divider"></div>

                            <div class="erp-ov-receipt-row is-grand">
                                <span>Grand total</span>
                                <span>{{ $this->formatMoney($grandTotal) }}</span>
                            </div>
                            <div class="erp-ov-receipt-row">
                                <span>Advance</span>
                                <span>{{ $this->formatMoney($advancePaid) }}</span>
                            </div>
                            @if ($dueCollected > 0.009)
                                <div class="erp-ov-receipt-row">
                                    <span>Due collected</span>
                                    <span>{{ $this->formatMoney($dueCollected) }}</span>
                                </div>
                            @endif
                            <div class="erp-ov-receipt-row">
                                <span>Total paid</span>
                                <span class="is-paid">{{ $this->formatMoney($totalPaid) }}</span>
                            </div>

                            <div class="erp-ov-receipt-divider"></div>

                            <div class="erp-ov-receipt-row is-due-final">
                                <span>Due</span>
                                @if ($isForfeited)
                                    <span class="is-muted">Forfeited</span>
                                @elseif ($dueAmt <= 0.009 && ! $isCancelled)
                                    <span class="is-paid">৳ 0 &#10003;</span>
                                @else
                                    <span class="is-due">{{ $this->formatMoney($dueAmt) }}</span>
                                @endif
                            </div>
                        </div>
                    </section>
                @endif

                {{-- Polish, Quality Check & Customer Confirmation panel (when relevant for Showroom/Admin) --}}
                @if (! $isFactory && in_array($order->internal_status, [\App\Enums\OrderStatus::PolishRunning, \App\Enums\OrderStatus::ReadyToDelivery], true) && $order->fulfillment_source === \App\Enums\FulfillmentSource::Factory)
                    <section class="erp-ov-card">
                        <div class="erp-ov-card-head">
                            <h2 class="erp-ov-card-title">Polish, Quality Check &amp; Customer Confirmation</h2>
                        </div>
                        @include('filament.infolists.polish-confirmation-panel', ['record' => $order])
                    </section>
                @endif

                {{-- 5 & 6. ORDER INFO (Collapsible on phone, open on desktop; zero "—" rows; fixed QC display) --}}
                <section
                    class="erp-ov-card erp-ov-collapsible"
                    x-data="{ open: window.innerWidth >= 1024 }"
                >
                    <button type="button" class="erp-ov-collapse-head" x-on:click="open = !open" :aria-expanded="open.toString()">
                        <span class="erp-ov-card-title">Order Info</span>
                        <svg class="erp-ov-chevron" :class="open ? 'is-open' : ''" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                        </svg>
                    </button>

                    <div x-show="open" x-cloak class="erp-ov-kv-list">
                        @foreach ($infoRows as $row)
                            <div class="erp-ov-kv-row">
                                <span class="erp-ov-kv-label">{{ $row['label'] }}</span>
                                <span class="erp-ov-kv-val {{ ! empty($row['tone']) ? 'is-'.$row['tone'] : '' }}">{{ $row['value'] }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>

                {{-- 9. HISTORY LAZY TABS --}}
                <section class="erp-ov-card">
                    <div class="erp-ov-card-head">
                        <h2 class="erp-ov-card-title">History &amp; Files</h2>
                    </div>
                    @include('filament.infolists.order-lazy-tabs', ['record' => $order])
                </section>
            </div>

            {{-- RIGHT COLUMN (Sticky ~340px on Desktop >= 1024px) --}}
            <aside class="erp-ov-right">
                {{-- 2. PRIMARY ACTION (Desktop & Tablet card; Phone uses sticky bottom bar below) --}}
                @if ($primaryAction)
                    <div class="erp-ov-card erp-ov-primary-card-desktop">
                        @if ($primaryAction['type'] === 'url')
                            <a
                                href="{{ $primaryAction['target'] }}"
                                @if (! empty($primaryAction['new_tab'])) target="_blank" rel="noopener noreferrer" @endif
                                class="erp-ov-primary-btn is-{{ $primaryAction['tone'] }}"
                            >
                                {{ $primaryAction['label'] }}
                            </a>
                        @else
                            <button
                                type="button"
                                wire:click="mountAction('{{ $primaryAction['target'] }}')"
                                class="erp-ov-primary-btn is-{{ $primaryAction['tone'] }}"
                            >
                                {{ $primaryAction['label'] }}
                            </button>
                        @endif
                    </div>
                @endif

                {{-- 1. PROGRESS STEPPER CARD --}}
                @if (! $isCancelled)
                    <section class="erp-ov-card">
                        <div class="erp-ov-card-head">
                            <h2 class="erp-ov-card-title">Progress</h2>
                        </div>
                        <ol class="erp-ov-stepper">
                            @foreach ($steps as $step)
                                <li class="erp-ov-step is-{{ $step['state'] }}">
                                    <span class="erp-ov-step-dot" aria-hidden="true">
                                        @if ($step['state'] === 'done')
                                            &#10003;
                                        @endif
                                    </span>
                                    <span class="erp-ov-step-label">{{ $step['label'] }}</span>
                                    @if ($step['date'])
                                        <span class="erp-ov-step-date">{{ $step['date'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endif

                {{-- 5. CUSTOMER & DELIVERY (Collapsible, collapsed by default on phone) --}}
                @if ($customer)
                    <section
                        class="erp-ov-card erp-ov-collapsible"
                        x-data="{ open: window.innerWidth >= 1024 }"
                    >
                        <button type="button" class="erp-ov-collapse-head" x-on:click="open = !open" :aria-expanded="open.toString()">
                            <span class="erp-ov-card-title">Customer &amp; Delivery</span>
                            <svg class="erp-ov-chevron" :class="open ? 'is-open' : ''" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                            </svg>
                        </button>

                        <div x-show="open" x-cloak class="erp-ov-kv-list">
                            @if (! $isFactory && filled($customer->primary_phone))
                                <div class="erp-ov-kv-row is-contact">
                                    <div>
                                        <span class="erp-ov-kv-label">Primary phone</span>
                                        <div class="erp-ov-kv-val">{{ $customer->primary_phone }}</div>
                                    </div>
                                    <div class="erp-ov-mini-contact">
                                        @if ($primaryTel)
                                            <a href="{{ $primaryTel }}" class="erp-ov-icon-btn is-sm is-call" aria-label="Call primary">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" /></svg>
                                            </a>
                                        @endif
                                        @if ($primaryWa)
                                            <a href="{{ $primaryWa }}" target="_blank" rel="noopener noreferrer" class="erp-ov-icon-btn is-sm is-wa" aria-label="WhatsApp primary">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" /></svg>
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endif

                            @if (! $isFactory && $altPhone !== '')
                                <div class="erp-ov-kv-row is-contact">
                                    <div>
                                        <span class="erp-ov-kv-label">Alternate phone</span>
                                        <div class="erp-ov-kv-val">{{ $altPhone }}</div>
                                    </div>
                                    <div class="erp-ov-mini-contact">
                                        @if ($altTel)
                                            <a href="{{ $altTel }}" class="erp-ov-icon-btn is-sm is-call" aria-label="Call alternate">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" /></svg>
                                            </a>
                                        @endif
                                        @if ($altWa)
                                            <a href="{{ $altWa }}" target="_blank" rel="noopener noreferrer" class="erp-ov-icon-btn is-sm is-wa" aria-label="WhatsApp alternate">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" /></svg>
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endif

                            @if (! $isFactory && filled($customer->email))
                                <div class="erp-ov-kv-row">
                                    <span class="erp-ov-kv-label">Email</span>
                                    <span class="erp-ov-kv-val">{{ $customer->email }}</span>
                                </div>
                            @endif

                            @if ($fullAddress !== '')
                                <div class="erp-ov-kv-row is-stack">
                                    <span class="erp-ov-kv-label">Delivery address</span>
                                    <span class="erp-ov-kv-val">{{ $fullAddress }}</span>
                                </div>
                            @endif
                        </div>
                    </section>
                @endif

                {{-- 7. COMPACT WHATSAPP CARD (hidden for Factory Manager) --}}
                @if ($canSeeMoney && count($waRows) > 0)
                    @php
                        $invoicePdfUrl = route('erp.orders.invoice', $order);
                        $invoiceFileName = $order->invoice_no.'.pdf';
                        $anyPdfRow = collect($waRows)->contains(fn (array $r): bool => ! empty($r['has_pdf']));
                    @endphp
                    <section
                        id="whatsapp-section"
                        class="erp-ov-card"
                        x-data="{
                            canShareFiles: false,
                            sharingPdf: false,
                            hintDismissed: false,
                            init() {
                                try {
                                    this.hintDismissed = window.localStorage.getItem('erp_wa_pdf_hint_seen') === '1';
                                } catch (e) {}
                                try {
                                    if (navigator.share && navigator.canShare) {
                                        const probe = new File([''], 'probe.pdf', { type: 'application/pdf' });
                                        this.canShareFiles = navigator.canShare({ files: [probe] });
                                    }
                                } catch (e) {
                                    this.canShareFiles = false;
                                }
                            },
                            dismissHint() {
                                this.hintDismissed = true;
                                try { window.localStorage.setItem('erp_wa_pdf_hint_seen', '1'); } catch (e) {}
                            },
                            async shareOrDownloadPdf() {
                                if (this.sharingPdf) return;
                                const url = @js($invoicePdfUrl);
                                const fileName = @js($invoiceFileName);
                                if (this.canShareFiles) {
                                    this.sharingPdf = true;
                                    try {
                                        const res = await fetch(url, { credentials: 'same-origin' });
                                        if (!res.ok) throw new Error('Fetch failed');
                                        const blob = await res.blob();
                                        const file = new File([blob], fileName, { type: 'application/pdf' });
                                        await navigator.share({ files: [file], title: fileName });
                                        this.$wire.logWhatsappPdfAction('pdf_share');
                                        this.dismissHint();
                                    } catch (e) {
                                        if (e && e.name !== 'AbortError') {
                                            window.open(url, '_blank', 'noopener,noreferrer');
                                            this.$wire.logWhatsappPdfAction('pdf_download');
                                        }
                                    } finally {
                                        this.sharingPdf = false;
                                    }
                                } else {
                                    this.$wire.logWhatsappPdfAction('pdf_download');
                                    const a = document.createElement('a');
                                    a.href = url;
                                    a.download = fileName;
                                    a.target = '_blank';
                                    a.rel = 'noopener noreferrer';
                                    document.body.appendChild(a);
                                    a.click();
                                    a.remove();
                                }
                            },
                        }"
                    >
                        <div class="erp-ov-card-head">
                            <h2 class="erp-ov-card-title">WhatsApp</h2>
                        </div>

                        @if ($this->deliveryChargeChangedAfterWhatsapp() && ! empty($waRows))
                            @php
                                $primaryWaAction = $waRows[0]['action'] ?? 'whatsapp_order_confirmed';
                            @endphp
                            <div style="margin-bottom:10px;padding:10px 12px;border-radius:10px;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:0.82rem;font-weight:600;">
                                <span>Delivery charge changed. Send the updated invoice</span>
                                <button
                                    type="button"
                                    wire:click="mountAction('{{ $primaryWaAction }}')"
                                    class="erp-ov-wa-open-btn is-resend"
                                >
                                    Resend
                                </button>
                            </div>
                        @endif

                        @if ($anyPdfRow)
                            <div x-show="!hintDismissed" class="erp-ov-wa-hint">
                                <span x-show="canShareFiles">Send the message first, then tap Share PDF and choose the customer's chat.</span>
                                <span x-show="!canShareFiles">Download, then attach it in WhatsApp.</span>
                                <button type="button" class="erp-ov-wa-hint-close" @click="dismissHint()" aria-label="Dismiss tip">×</button>
                            </div>
                        @endif

                        <div class="erp-ov-wa-list">
                            @foreach ($waRows as $waRow)
                                @php $isSent = ($waRow['sent_count'] ?? 0) > 0; @endphp
                                <div class="erp-ov-wa-row">
                                    <div class="erp-ov-wa-meta">
                                        <div class="erp-ov-wa-title-line">
                                            <span class="erp-ov-wa-name">{{ $waRow['label'] }}</span>
                                            @if ($isSent)
                                                <span class="erp-ov-wa-pill is-sent">✓ Sent {{ $waRow['sent_count'] }}×</span>
                                            @else
                                                <span class="erp-ov-wa-pill is-unsent">Not sent</span>
                                            @endif
                                        </div>
                                        @if ($isSent && ! empty($waRow['sent_meta']))
                                            <span class="erp-ov-wa-log">{{ $waRow['sent_meta'] }}</span>
                                        @endif
                                    </div>
                                    <div class="erp-ov-wa-actions">
                                        @if (! empty($waRow['has_pdf']))
                                            <button
                                                type="button"
                                                @click="shareOrDownloadPdf()"
                                                :disabled="sharingPdf"
                                                class="erp-ov-wa-pdf-btn"
                                                :title="canShareFiles ? 'Share invoice PDF via WhatsApp' : 'Download invoice PDF to attach in WhatsApp'"
                                            >
                                                <span x-show="canShareFiles && !sharingPdf">📎 Share PDF</span>
                                                <span x-show="canShareFiles && sharingPdf">Preparing...</span>
                                                <span x-show="!canShareFiles">⬇ Download PDF</span>
                                            </button>
                                        @endif
                                        <button
                                            type="button"
                                            wire:click="mountAction('{{ $waRow['action'] }}')"
                                            class="erp-ov-wa-open-btn {{ $isSent ? 'is-resend' : 'is-send' }}"
                                            title="{{ $isSent ? 'Resend' : 'Send' }} WhatsApp: {{ $waRow['label'] }}"
                                            aria-label="{{ $isSent ? 'Resend' : 'Send' }} WhatsApp: {{ $waRow['label'] }}"
                                        >
                                            {{ $isSent ? 'Resend' : 'Send' }}
                                        </button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- 8. BANGLA SHORT SUMMARY (Collapsed by default, Copy button visible on collapsed header) --}}
                <section
                    class="erp-ov-card erp-ov-summary-card"
                    x-data="{
                        open: false,
                        copied: false,
                        copySummary() {
                            const text = this.$refs.summaryText.value;
                            if (navigator.clipboard && window.isSecureContext) {
                                navigator.clipboard.writeText(text).then(() => {
                                    this.copied = true;
                                    setTimeout(() => this.copied = false, 2000);
                                });
                            } else {
                                this.$refs.summaryText.select();
                                document.execCommand('copy');
                                this.copied = true;
                                setTimeout(() => this.copied = false, 2000);
                            }
                        }
                    }"
                >
                    <textarea x-ref="summaryText" readonly class="erp-ov-sr-textarea" aria-hidden="true">{{ $summaryText }}</textarea>

                    <div class="erp-ov-summary-head">
                        <button type="button" class="erp-ov-summary-toggle" x-on:click="open = !open" :aria-expanded="open.toString()">
                            <span class="erp-ov-card-title">Short Summary (বাংলা)</span>
                            <svg class="erp-ov-chevron" :class="open ? 'is-open' : ''" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                            </svg>
                        </button>

                        <button type="button" x-on:click.stop="copySummary()" class="erp-ov-copy-btn">
                            <span x-show="!copied">Copy Summary</span>
                            <span x-show="copied" x-cloak class="is-copied">Copied!</span>
                        </button>
                    </div>

                    <div x-show="open" x-cloak class="erp-ov-summary-body">
                        <pre class="erp-ov-summary-pre">{{ $summaryText }}</pre>

                        @if ($canVerifyInline || $canApproveInline)
                            <div class="erp-ov-summary-inline-actions">
                                @if ($canVerifyInline)
                                    <button type="button" wire:click="replaceMountedAction('verify_payment')" class="erp-ov-inline-btn is-info">
                                        Verify Payment
                                    </button>
                                @endif
                                @if ($canApproveInline)
                                    <button type="button" wire:click="replaceMountedAction('approve_order')" class="erp-ov-inline-btn is-success">
                                        Approve Order
                                    </button>
                                @endif
                            </div>
                        @endif

                        @if (count($visualPhotos) > 0)
                            <div class="erp-ov-summary-photos">
                                @foreach ($visualPhotos as $photo)
                                    <a href="{{ $photo['url'] }}" target="_blank" rel="noopener" title="{{ $photo['badge'] }}" class="erp-ov-summary-photo erp-summary-photo-card">
                                        <img src="{{ $photo['thumb_url'] ?? $photo['url'] }}" alt="{{ $photo['title'] }}" width="80" height="80" loading="lazy">
                                        <span class="erp-summary-photo-badge {{ $photo['badge_class'] }}">{{ $photo['badge'] }}</span>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </section>
            </aside>
        </div>

        {{-- 2. PHONE STICKY BOTTOM PRIMARY ACTION BAR (global bottom nav is hidden on this page) --}}
        @if ($primaryAction)
            <div class="erp-ov-sticky-bar-phone">
                @if ($primaryAction['type'] === 'url')
                    <a
                        href="{{ $primaryAction['target'] }}"
                        @if (! empty($primaryAction['new_tab'])) target="_blank" rel="noopener noreferrer" @endif
                        class="erp-ov-primary-btn is-{{ $primaryAction['tone'] }}"
                    >
                        {{ $primaryAction['label'] }}
                    </a>
                @else
                    <button
                        type="button"
                        wire:click="mountAction('{{ $primaryAction['target'] }}')"
                        class="erp-ov-primary-btn is-{{ $primaryAction['tone'] }}"
                    >
                        {{ $primaryAction['label'] }}
                    </button>
                @endif
            </div>
        @endif
        @if ($deliveryChargeModalOpen && $this->canEditDeliveryChargeAfterApproval())
            @php
                $baseWithoutDelivery = round((float) $order->sub_total - (float) $order->discount + (float) ($order->mattress_price ?? 0), 2);
                $oldTotalVal = (float) $order->grand_total;
                $oldDueVal = (float) $order->due_amount;
                $paidVal = (float) $order->total_paid;
            @endphp
            <div
                style="position:fixed;inset:0;z-index:60;background:rgba(28,25,23,0.55);display:flex;align-items:center;justify-content:center;padding:16px;"
                x-data="{
                    amount: @entangle('deliveryChargeAmountInput'),
                    isFree: @entangle('deliveryChargeFreeInput'),
                    baseExclDelivery: @js($baseWithoutDelivery),
                    oldTotal: @js($oldTotalVal),
                    oldDue: @js($oldDueVal),
                    paid: @js($paidVal),
                    get parsedDelivery() {
                        if (this.isFree) return 0;
                        const n = parseFloat(String(this.amount || '').replace(/,/g, '').trim());
                        return (!isNaN(n) && n > 0) ? Math.round(n * 100) / 100 : 0;
                    },
                    get newTotal() {
                        return Math.round((this.baseExclDelivery + this.parsedDelivery) * 100) / 100;
                    },
                    get newDue() {
                        return Math.round((this.newTotal - this.paid) * 100) / 100;
                    },
                    get isBelowPaid() {
                        return this.newTotal < this.paid;
                    },
                    fmt(v) {
                        return '৳ ' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
                    },
                }"
                role="dialog"
                aria-modal="true"
                aria-label="Set delivery charge"
            >
                <div style="width:100%;max-width:420px;background:#fff;border-radius:16px;padding:18px;box-shadow:0 20px 50px rgba(0,0,0,0.22);border:1px solid #e7e5e4;">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                        <h3 style="margin:0;font-size:1rem;font-weight:700;color:#1c1917;">Set delivery charge</h3>
                        <button type="button" wire:click="closeDeliveryChargeModal" style="background:none;border:none;font-size:1.25rem;color:#78716c;cursor:pointer;" aria-label="Close">×</button>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:12px;">
                        <label style="display:block;">
                            <span style="display:block;font-size:0.8rem;font-weight:600;color:#44403c;margin-bottom:4px;">Delivery charge (৳)</span>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                inputmode="decimal"
                                x-model="amount"
                                @input="if (String($event.target.value || '').trim() !== '' && parseFloat($event.target.value) > 0) isFree = false"
                                :disabled="isFree"
                                placeholder="Leave empty if not decided yet"
                                style="width:100%;height:42px;padding:0 12px;border-radius:10px;border:1px solid #d6d3d1;font-size:0.95rem;"
                            >
                        </label>

                        <label style="display:flex;align-items:center;gap:8px;font-size:0.88rem;font-weight:600;color:#292524;cursor:pointer;">
                            <input
                                type="checkbox"
                                x-model="isFree"
                                @change="if (isFree) amount = ''"
                                style="width:18px;height:18px;accent-color:#b45309;"
                            >
                            <span>Free delivery</span>
                        </label>

                        <label style="display:block;">
                            <span style="display:block;font-size:0.8rem;font-weight:600;color:#44403c;margin-bottom:4px;">Reason (optional)</span>
                            <input
                                type="text"
                                wire:model="deliveryChargeReasonInput"
                                maxlength="200"
                                placeholder="e.g. Agreed delivery van fare"
                                style="width:100%;height:40px;padding:0 12px;border-radius:10px;border:1px solid #d6d3d1;font-size:0.88rem;"
                            >
                        </label>

                        <div style="padding:10px 12px;border-radius:10px;background:#fafaf9;border:1px solid #e7e5e4;font-size:0.82rem;color:#44403c;display:flex;flex-direction:column;gap:4px;">
                            <div style="display:flex;justify-content:space-between;">
                                <span>Total:</span>
                                <strong><span x-text="fmt(oldTotal)"></span> → <span x-text="fmt(newTotal)"></span></strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;">
                                <span>Due:</span>
                                <strong><span x-text="fmt(oldDue)"></span> → <span x-text="fmt(Math.max(0, newDue))"></span></strong>
                            </div>
                        </div>

                        <template x-if="isBelowPaid">
                            <div style="padding:8px 10px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:0.8rem;font-weight:600;">
                                New total cannot be lower than the amount already paid (<span x-text="fmt(paid)"></span>).
                            </div>
                        </template>

                        @if ($deliveryChargeModalError)
                            <div style="padding:8px 10px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:0.8rem;font-weight:600;">
                                {{ $deliveryChargeModalError }}
                            </div>
                        @endif

                        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:4px;">
                            <button
                                type="button"
                                wire:click="closeDeliveryChargeModal"
                                style="padding:8px 14px;border-radius:10px;border:1px solid #d6d3d1;background:#fff;color:#44403c;font-size:0.86rem;font-weight:600;cursor:pointer;"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                wire:click="saveDeliveryCharge"
                                :disabled="isBelowPaid"
                                style="padding:8px 16px;border-radius:10px;border:none;background:#b45309;color:#fff;font-size:0.86rem;font-weight:700;cursor:pointer;"
                            >
                                Save
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
