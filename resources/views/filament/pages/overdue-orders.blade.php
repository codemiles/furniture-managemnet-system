@php
    $data = $this->overdueData;
    $overdueTotal = $data['overdue_total'];
    $counts = $data['counts'];
    $orders = $data['orders'];
    $canSeePhone = $this->canSeePhone();
@endphp

<x-filament-panels::page class="erp-overdue-page">
    <div style="display:flex;flex-direction:column;gap:12px;">
        {{-- Header --}}
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:8px;">
                <h1 style="margin:0;font-size:1.3rem;font-weight:800;color:#1c1917;letter-spacing:-0.01em;">Overdue Orders</h1>
                <span style="display:inline-flex;align-items:center;padding:2px 9px;border-radius:999px;font-size:0.78rem;font-weight:700;background:{{ $overdueTotal > 0 ? '#fef2f2' : '#ecfdf5' }};color:{{ $overdueTotal > 0 ? '#b91c1c' : '#047857' }};border:1px solid {{ $overdueTotal > 0 ? '#fecaca' : '#a7f3d0' }};">
                    {{ $overdueTotal }} late
                </span>
            </div>
        </div>

        {{-- Bucket Filter Chips --}}
        <div class="erp-v-chips" role="tablist" aria-label="Filter overdue orders">
            @foreach ([
                'all' => ['label' => 'All overdue', 'count' => $counts['all']],
                '1_3' => ['label' => '1–3 days', 'count' => $counts['1_3']],
                '4_7' => ['label' => '4–7 days', 'count' => $counts['4_7']],
                '7_plus' => ['label' => '7+ days', 'count' => $counts['7_plus']],
                'due_today' => ['label' => 'Due today', 'count' => $counts['due_today']],
            ] as $key => $meta)
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $bucket === $key ? 'true' : 'false' }}"
                    wire:click="setBucket('{{ $key }}')"
                    class="erp-stk-chip {{ $bucket === $key ? 'is-active' : '' }}"
                >
                    <span>{{ $meta['label'] }}</span>
                    <span class="erp-stk-chip-count">{{ $meta['count'] }}</span>
                </button>
            @endforeach
        </div>

        {{-- Empty State or Cards --}}
        @if ($orders->isEmpty())
            <div style="padding:36px 20px;border-radius:14px;border:1px solid #e7e5e4;background:#fff;text-align:center;">
                <div style="display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:999px;background:#ecfdf5;color:#059669;margin-bottom:10px;">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                </div>
                <p style="margin:0;font-size:0.98rem;font-weight:700;color:#1c1917;">
                    {{ $bucket === 'due_today' ? 'No deliveries due today' : 'No late deliveries' }}
                </p>
                <p style="margin:4px 0 0;font-size:0.82rem;color:#78716c;">
                    All active orders in this view are on track.
                </p>
            </div>
        @else
            <div style="display:flex;flex-direction:column;gap:10px;" role="list">
                @foreach ($orders as $order)
                    @php
                        $daysLate = (int) $order->getAttribute('_days_late');
                        $badge = $this->statusBadge($order);
                        $viewUrl = $this->orderUrl($order);
                        $telHref = $canSeePhone ? $this->telUrl($order->customer?->primary_phone) : null;
                        $waHref = $canSeePhone ? $this->whatsappUrl($order->customer?->primary_phone) : null;
                        $dueAmt = (float) ($order->due_amount ?? 0);
                    @endphp
                    <article
                        role="listitem"
                        wire:key="ovd-{{ $order->id }}"
                        style="background:#fff;border:1px solid {{ $daysLate > 0 ? '#fecaca' : '#fde68a' }};border-left:4px solid {{ $daysLate > 0 ? '#dc2626' : '#d97706' }};border-radius:14px;padding:12px 14px;display:flex;flex-direction:column;gap:8px;"
                    >
                        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px;">
                            <a href="{{ $viewUrl }}" style="text-decoration:none;color:inherit;flex:1;min-width:0;">
                                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <span style="font-weight:800;font-size:0.92rem;color:#1c1917;">{{ $order->invoice_no }}</span>
                                    <span style="color:#a8a29e;">·</span>
                                    <span style="font-weight:700;font-size:0.9rem;color:#292524;">{{ $order->customer?->full_name ?? 'Customer' }}</span>
                                </div>
                                <div style="font-size:0.8rem;color:#57534e;margin-top:2px;">
                                    {{ $this->modelsSummary($order) }}@if ($order->salesManager?->name) · By {{ $order->salesManager->name }}@endif
                                </div>
                            </a>

                            <span style="flex-shrink:0;display:inline-flex;align-items:center;padding:3px 9px;border-radius:999px;font-size:0.74rem;font-weight:800;background:{{ $daysLate > 0 ? '#fef2f2' : '#fffbeb' }};color:{{ $daysLate > 0 ? '#b91c1c' : '#b45309' }};border:1px solid {{ $daysLate > 0 ? '#fecaca' : '#fde68a' }};white-space:nowrap;">
                                {{ $daysLate > 0 ? ($daysLate === 1 ? '1 day late' : "{$daysLate} days late") : 'Due today' }}
                            </span>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                <span class="erp-ord-status-pill" data-tone="{{ $badge['tone'] }}" style="font-size:0.72rem;padding:2px 8px;">
                                    <span>{{ $badge['label'] }}</span>
                                </span>
                                <span style="font-size:0.78rem;color:#57534e;">
                                    Delivery: <strong>{{ $order->expected_delivery_date?->format('d M Y') }}</strong>
                                </span>
                            </div>

                            <div style="display:flex;align-items:center;gap:8px;">
                                <span style="font-size:0.82rem;font-weight:700;color:{{ $dueAmt > 0.009 ? '#b45309' : '#047857' }};">
                                    {{ $dueAmt > 0.009 ? 'Due '.$this->formatMoney($dueAmt) : 'All paid ✓' }}
                                </span>
                                @if ($telHref)
                                    <a href="{{ $telHref }}" title="Call customer" aria-label="Call customer" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:999px;background:#f5f5f4;color:#292524;border:1px solid #e7e5e4;text-decoration:none;">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z" />
                                        </svg>
                                    </a>
                                @endif
                                @if ($waHref)
                                    <a href="{{ $waHref }}" target="_blank" rel="noopener noreferrer" title="WhatsApp customer" aria-label="WhatsApp customer" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:999px;background:#ecfdf5;color:#15803d;border:1px solid #a7f3d0;text-decoration:none;">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                            <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2Z" />
                                        </svg>
                                    </a>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>
