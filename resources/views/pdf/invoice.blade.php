<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $displayInvoiceNo }}</title>
    <style>
        body { font-family: Helvetica, DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #1c1917; margin: 28px; line-height: 1.45; }
        .top-table { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #292524; padding-bottom: 12px; margin-bottom: 18px; }
        .top-table td { vertical-align: top; padding-bottom: 10px; }
        .company-name { font-size: 17px; font-weight: bold; color: #1c1917; letter-spacing: 0.3px; }
        .muted { color: #78716c; font-size: 9.5px; }
        .invoice-title { font-size: 14px; font-weight: bold; text-align: right; color: #1c1917; letter-spacing: 0.6px; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 3px; font-size: 9.5px; font-weight: bold; }
        .badge-unpaid { background: #f5f5f4; color: #57534e; border: 1px solid #d6d3d1; }
        .badge-partial { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
        .badge-paid { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
        .badge-forfeited { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .info-grid { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .info-grid td { border: 1px solid #e7e5e4; padding: 9px 11px; vertical-align: top; background: #fafaf9; }
        .items-table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .items-table th, .items-table td { border-bottom: 1px solid #e7e5e4; padding: 8px 7px; text-align: left; }
        .items-table th { border-top: 1px solid #d6d3d1; border-bottom: 1.5px solid #292524; background: #fafaf9; font-weight: bold; font-size: 10px; text-transform: uppercase; color: #57534e; }
        .text-right { text-align: right; }
        .bottom-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .bottom-table td { vertical-align: top; }
        .totals-table { width: 100%; border-collapse: collapse; }
        .totals-table td, .totals-table th { border-bottom: 1px solid #e7e5e4; padding: 6px 8px; }
        .totals-table th { text-align: left; color: #57534e; font-weight: normal; }
        .totals-grand th, .totals-grand td { border-top: 1.5px solid #292524; border-bottom: 1.5px solid #292524; font-weight: bold; color: #1c1917; background: #fafaf9; }
        .qr-box { border: 1px solid #e7e5e4; padding: 12px; text-align: center; background: #fafaf9; }
        .footer { margin-top: 22px; border-top: 1px solid #e7e5e4; padding-top: 8px; font-size: 9.5px; color: #78716c; }
    </style>
</head>
<body>
    <table class="top-table">
        <tr>
            <td style="width: 64%;">
                @if ($logoDataUri)
                    <img src="{{ $logoDataUri }}" alt="Logo" style="height: 48px; margin-bottom: 6px;"><br>
                @endif
                <div class="company-name">{{ config('erp.company_name') }}</div>
                <div class="muted">{{ config('erp.company_address') }}</div>
                <div class="muted">Phone: {{ config('erp.company_phone') }}</div>
            </td>
            <td style="width: 36%; text-align: right;">
                <div class="invoice-title">
                    @if ($attachmentType === \App\Enums\AttachmentType::AllPaidInvoicePdf)
                        ALL PAID INVOICE
                    @elseif ($attachmentType === \App\Enums\AttachmentType::RevisedInvoicePdf)
                        REVISED INVOICE
                    @else
                        INVOICE
                    @endif
                </div>
                <div style="font-size: 13px; font-weight: bold; margin: 4px 0;">{{ $displayInvoiceNo }}</div>
                @php
                    $badgeClass = match ($order->payment_status) {
                        \App\Enums\PaymentStatus::AllPaid => 'badge-paid',
                        \App\Enums\PaymentStatus::PartialPaid => 'badge-partial',
                        \App\Enums\PaymentStatus::Forfeited => 'badge-forfeited',
                        default => 'badge-unpaid',
                    };
                @endphp
                <span class="badge {{ $badgeClass }}">{{ strtoupper($order->payment_status->label()) }}</span>
                <div class="muted" style="margin-top: 6px;">Issued: {{ $generatedAtDhaka }} (Dhaka)</div>
            </td>
        </tr>
    </table>

    <table class="info-grid">
        <tr>
            <td style="width: 55%;">
                <div class="muted" style="text-transform: uppercase; margin-bottom: 3px;">Billed To</div>
                <strong>{{ $order->customer->full_name }}</strong> ({{ $order->customer->customer_code }})<br>
                Phone: {{ $order->customer->primary_phone }}
                @if ($order->customer->alt_phone)
                    / {{ $order->customer->alt_phone }}
                @endif
                @if ($order->customer->email)
                    <br>Email: {{ $order->customer->email }}
                @endif
                @php
                    $legacyAddress = collect([
                        $order->customer->street_address,
                        $order->customer->area_thana,
                        $order->customer->district,
                    ])->filter()->implode(', ');
                    $displayLocation = $order->delivery_location ?: $legacyAddress;
                @endphp
                @if ($displayLocation)
                    <br><strong>Delivery Location:</strong> {{ $displayLocation }}
                @endif
            </td>
            <td style="width: 45%;">
                <div class="muted" style="text-transform: uppercase; margin-bottom: 3px;">Order Details</div>
                Approved: {{ $approvedAtDhaka }}<br>
                Expected Delivery: <strong>{{ $order->expected_delivery_date->format('d M Y') }}</strong><br>
                Source: {{ $order->fulfillment_source->label() }}<br>
                Sales Executive: {{ $order->salesManager?->name ?? '—' }}
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;">#</th>
                <th style="width: 28%;">Furniture Model</th>
                <th style="width: 31%;">Wood, Polish &amp; Specs</th>
                <th class="text-right" style="width: 8%;">Qty</th>
                <th class="text-right" style="width: 14%;">Unit Price</th>
                <th class="text-right" style="width: 14%;">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->model_code_snapshot }}</strong><br>
                        {{ $item->model_name_snapshot }}
                    </td>
                    <td>
                        Wood: {{ $item->wood_type ?: 'Standard' }}<br>
                        Polish: {{ $item->polish_color ?: 'Standard' }}
                        @if ($item->displaySize())
                            <br>Size: {{ $item->displaySize() }}
                        @endif
                        @if ($item->custom_notes)
                            <br><span class="muted">Notes: {{ $item->custom_notes }}</span>
                        @endif
                    </td>
                    <td class="text-right">{{ $item->quantity }}</td>
                    <td class="text-right">BDT {{ number_format((float) $item->unit_price, 2) }}</td>
                    <td class="text-right">BDT {{ number_format((float) $item->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="bottom-table">
        <tr>
            <td style="width: 46%; padding-right: 16px;">
                <div class="qr-box">
                    <div style="font-weight: bold; font-size: 10px; margin-bottom: 6px;">Scan QR for Live Order &amp; Payment Status</div>
                    <img src="{{ $qrDataUri }}" alt="Order Tracking QR" style="width: 112px; height: 112px;">
                    <div class="muted" style="margin-top: 6px; word-break: break-all;">{{ $trackingUrl }}</div>
                </div>
            </td>
            <td style="width: 54%;">
                <table class="totals-table">
                    <tr>
                        <th>Sub-Total</th>
                        <td class="text-right">BDT {{ number_format((float) $order->sub_total, 2) }}</td>
                    </tr>
                    <tr>
                        <th>Discount</th>
                        <td class="text-right">BDT {{ number_format((float) $order->discount, 2) }}</td>
                    </tr>
                    <tr>
                        <th>Delivery Charge</th>
                        <td class="text-right">BDT {{ number_format((float) $order->delivery_charge, 2) }}</td>
                    </tr>
                    <tr class="totals-grand">
                        <th>Grand Total</th>
                        <td class="text-right">BDT {{ number_format((float) $order->grand_total, 2) }}</td>
                    </tr>
                    <tr>
                        <th>Advance Paid</th>
                        <td class="text-right">BDT {{ number_format((float) $order->advance_paid, 2) }}</td>
                    </tr>
                    <tr>
                        <th>Total Paid</th>
                        <td class="text-right">BDT {{ number_format((float) $order->total_paid, 2) }}</td>
                    </tr>
                    <tr class="totals-grand">
                        <th>Remaining Due</th>
                        <td class="text-right">BDT {{ number_format((float) $order->due_amount, 2) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="footer">
        Thank you for choosing {{ config('erp.company_name') }}. Full remaining due is settled at or before delivery. Keep this QR link private.
    </div>
</body>
</html>
