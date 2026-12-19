@php
    use App\Enums\PaymentStatus;
    use App\Support\ErpMoney;

    $legacyAddress = collect([
        $order->customer->street_address,
        $order->customer->area_thana,
        $order->customer->district,
    ])->filter()->implode(', ');
    $displayAddress = trim((string) ($order->delivery_location ?: $legacyAddress));
    $displayAddressInline = preg_replace('/\s*\r?\n\s*/', ', ', $displayAddress) ?: '—';

    $phonesDisplay = trim((string) $order->customer->primary_phone);
    if (filled($order->customer->alt_phone)) {
        $phonesDisplay .= ', '.trim((string) $order->customer->alt_phone);
    }

    $paymentStatus = $order->payment_status;
    $isAllPaid = $paymentStatus === PaymentStatus::AllPaid && (float) $order->due_amount <= 0.009;
    $pillClass = match ($paymentStatus) {
        PaymentStatus::AllPaid => 'pill-paid',
        PaymentStatus::PartialPaid => 'pill-partial',
        PaymentStatus::Forfeited => 'pill-forfeited',
        default => 'pill-unpaid',
    };
    $pillText = strtoupper($paymentStatus->label());

    $discountVal = (float) $order->discount;
    $dueCollectedVal = (float) ($dueCollected ?? 0);

    $titleFontSize = strlen((string) $documentTitle) > 12 ? '13pt' : '22pt';
    $titleLetterSpacing = strlen((string) $documentTitle) > 12 ? '0.8pt' : '1.8pt';

    $termsCount = count($terms);
    $termsHalf = (int) ceil($termsCount / 2);
    $termsLeft = array_slice($terms, 0, $termsHalf, true);
    $termsRight = array_slice($terms, $termsHalf, null, true);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $documentTitle }} — {{ $displayInvoiceNo }}</title>
    <style>
        body {
            font-family: dejavusans, sans-serif;
            font-size: 9.2pt;
            color: #1F2937;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }

        /* 1. Thin 4px deep warm wood brown accent bar across the very top */
        .top-accent {
            height: 4px;
            background-color: #7A4A2A;
            margin-bottom: 16px;
        }

        /* 2. Header (Two columns, clean & airy) */
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        .header-table td {
            vertical-align: top;
        }
        .brand-left {
            width: 62%;
            padding-right: 12px;
        }
        .brand-inner {
            width: 100%;
            border-collapse: collapse;
        }
        .brand-inner td {
            vertical-align: top;
        }
        .logo-col {
            width: 24mm;
            padding-right: 10px;
        }
        .logo-img {
            max-height: 22mm;
            max-width: 22mm;
            width: auto;
            height: auto;
        }
        .company-name {
            font-size: 16pt;
            font-weight: bold;
            color: #111827;
            letter-spacing: 0.5pt;
            line-height: 1.15;
        }
        .company-meta {
            font-size: 8.2pt;
            color: #6B7280;
            line-height: 1.45;
            margin-top: 3px;
        }
        .brand-right {
            width: 38%;
            text-align: right;
        }
        .doc-title {
            font-weight: bold;
            color: #7A4A2A;
            letter-spacing: 1.8pt;
            line-height: 1.1;
        }
        .doc-number {
            font-size: 10.5pt;
            font-weight: bold;
            color: #1F2937;
            margin-top: 5px;
        }
        .doc-date {
            font-size: 8.5pt;
            color: #6B7280;
            margin-top: 2px;
        }
        .pill-wrap {
            margin-top: 6px;
        }
        .status-pill {
            display: inline-block;
            padding: 2px 8px;
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            border-radius: 10px;
        }
        .pill-paid {
            border: 1pt solid #15803D;
            color: #15803D;
        }
        .pill-partial {
            border: 1pt solid #B45309;
            color: #B45309;
        }
        .pill-forfeited,
        .pill-unpaid {
            border: 1pt solid #6B7280;
            color: #6B7280;
        }
        .divider {
            border: 0;
            border-top: 1px solid #E5E7EB;
            margin: 0 0 14px 0;
        }

        /* 3. Info Section (Two columns, no boxes, uppercase gray labels) */
        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .info-table > tbody > tr > td {
            vertical-align: top;
        }
        .billed-col {
            width: 54%;
            padding-right: 16px;
        }
        .details-col {
            width: 46%;
        }
        .section-eyebrow {
            font-size: 7.5pt;
            font-weight: bold;
            color: #6B7280;
            letter-spacing: 0.9pt;
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        .cust-name {
            font-size: 10.5pt;
            font-weight: bold;
            color: #111827;
            line-height: 1.3;
        }
        .cust-sub {
            font-size: 8.5pt;
            color: #4B5563;
            margin-top: 2px;
            line-height: 1.45;
        }
        .details-kv {
            width: 100%;
            border-collapse: collapse;
        }
        .details-kv td {
            padding: 2px 0;
            font-size: 8.5pt;
            vertical-align: top;
        }
        .dk {
            color: #6B7280;
            text-align: right;
            padding-right: 8px;
            white-space: nowrap;
        }
        .dv {
            color: #1F2937;
            font-weight: bold;
            text-align: right;
            width: 48%;
        }

        /* 4. Items Table (Modern: light header, no vertical lines, thin horizontal dividers) */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .items-table th {
            background-color: #F3F4F6;
            color: #6B7280;
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            text-transform: uppercase;
            padding: 8px 8px;
            text-align: left;
            border-bottom: 1px solid #E5E7EB;
        }
        .items-table td {
            padding: 9px 8px;
            border-bottom: 1px solid #E5E7EB;
            vertical-align: top;
            font-size: 8.8pt;
            color: #1F2937;
        }
        .col-num { width: 6%; color: #6B7280; }
        .col-item { width: 49%; }
        .col-qty { width: 9%; text-align: center; }
        .col-price { width: 18%; text-align: right; white-space: nowrap; }
        .col-amt { width: 18%; text-align: right; font-weight: bold; white-space: nowrap; }
        .item-name {
            font-weight: bold;
            color: #111827;
        }
        .item-code {
            color: #6B7280;
            font-size: 8pt;
            font-weight: normal;
        }
        .item-specs {
            font-size: 7.8pt;
            color: #6B7280;
            margin-top: 3px;
            line-height: 1.35;
        }

        /* 5. Bottom Row (QR Left + Clean Totals Right) */
        .bottom-row {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .bottom-row > tbody > tr > td {
            vertical-align: top;
        }
        .qr-col {
            width: 45%;
            padding-right: 16px;
            padding-top: 4px;
        }
        .qr-img {
            width: 28mm;
            height: 28mm;
        }
        .qr-label {
            font-size: 8pt;
            color: #6B7280;
            margin-top: 6px;
        }
        .qr-domain {
            font-size: 8pt;
            font-weight: bold;
            color: #374151;
            margin-top: 2px;
        }
        .totals-col {
            width: 55%;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }
        .totals-table th,
        .totals-table td {
            padding: 4px 0;
            font-size: 8.8pt;
        }
        .totals-table th {
            text-align: left;
            font-weight: normal;
            color: #6B7280;
        }
        .totals-table td {
            text-align: right;
            color: #1F2937;
            white-space: nowrap;
        }
        .totals-divider td,
        .totals-divider th {
            border-top: 1px solid #E5E7EB;
            padding-top: 6px;
        }
        .totals-grand th,
        .totals-grand td {
            font-weight: bold;
            color: #111827;
            font-size: 9.5pt;
            padding-bottom: 7px;
        }
        .due-box-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }
        .due-box-table td {
            padding: 8px 10px;
            background-color: #FAF5F0;
        }
        .due-box-table td.due-label {
            border-left: 3px solid #7A4A2A;
        }
        .due-box-table.is-paid td {
            background-color: #F0FDF4;
        }
        .due-box-table.is-paid td.due-label {
            border-left: 3px solid #15803D;
            color: #15803D;
        }
        .due-label {
            font-size: 8pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            text-transform: uppercase;
            color: #7A4A2A;
            text-align: left;
        }
        .due-val {
            font-size: 13pt;
            font-weight: bold;
            color: #7A4A2A;
            text-align: right;
            white-space: nowrap;
        }
        .paid-full-text {
            font-size: 10.5pt;
            font-weight: bold;
            color: #15803D;
            text-align: right;
        }

        /* 6, 7, 8. Signatures, Terms (2 columns) & Footer */
        .closing-section {
            page-break-inside: avoid;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 26px;
            margin-bottom: 16px;
        }
        .sig-table td {
            width: 50%;
            vertical-align: bottom;
        }
        .sig-left {
            text-align: left;
        }
        .sig-right {
            text-align: right;
        }
        .sig-line {
            display: inline-block;
            width: 165px;
            border-top: 1px solid #D1D5DB;
            padding-top: 5px;
            font-size: 8pt;
            color: #6B7280;
            text-align: center;
        }

        .terms-block {
            border-top: 1px solid #E5E7EB;
            padding-top: 10px;
            margin-bottom: 12px;
        }
        .terms-heading {
            font-size: 8pt;
            font-weight: bold;
            color: #374151;
            text-transform: uppercase;
            letter-spacing: 0.6pt;
            margin-bottom: 5px;
        }
        .terms-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .terms-grid td {
            width: 50%;
            vertical-align: top;
            font-size: 7.8pt;
            color: #4B5563;
            line-height: 1.42;
        }
        .terms-grid td.t-left {
            padding-right: 12px;
        }
        .terms-grid td.t-right {
            padding-left: 12px;
        }
        .term-item {
            margin-bottom: 3px;
        }

        .footer-bar {
            border-top: 1px solid #E5E7EB;
            padding-top: 8px;
            text-align: center;
            font-size: 7.8pt;
            color: #6B7280;
        }
    </style>
</head>
<body>

    {{-- 1. Top 4px Brand Accent Bar --}}
    <div class="top-accent"></div>

    {{-- 2. Header --}}
    <table class="header-table">
        <tr>
            <td class="brand-left">
                <table class="brand-inner">
                    <tr>
                        @if ($logoDataUri)
                            <td class="logo-col">
                                <img src="{{ $logoDataUri }}" alt="{{ $company['name'] }}" class="logo-img">
                            </td>
                        @endif
                        <td>
                            <div class="company-name">{{ strtoupper($company['name']) }}</div>
                            <div class="company-meta">
                                {{ $company['tagline'] }}<br>
                                {{ $company['address'] }}<br>
                                Phone: {{ $company['phones'] }}
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
            <td class="brand-right">
                <div class="doc-title" style="font-size: {{ $titleFontSize }}; letter-spacing: {{ $titleLetterSpacing }}; white-space: nowrap;">{{ $documentTitle }}</div>
                <div class="doc-number">{{ $displayInvoiceNo }}</div>
                <div class="doc-date">Date: {{ $invoiceDateDhaka }}</div>
                @if (! $isDraft)
                    <div class="pill-wrap">
                        <span class="status-pill {{ $pillClass }}">{{ $pillText }}</span>
                    </div>
                @endif
            </td>
        </tr>
    </table>

    <hr class="divider">

    {{-- 3. Info Section --}}
    <table class="info-table">
        <tr>
            <td class="billed-col">
                <div class="section-eyebrow">Billed To</div>
                <div class="cust-name">{{ $order->customer->full_name }}</div>
                <div class="cust-sub">
                    ID: {{ $order->customer->customer_code }} &middot; {{ $phonesDisplay }}<br>
                    {{ $displayAddressInline }}
                </div>
            </td>
            <td class="details-col" style="text-align: right;">
                <div class="section-eyebrow" style="text-align: right;">Order Details</div>
                <table class="details-kv">
                    <tr>
                        <td class="dk">Approved :</td>
                        <td class="dv">{{ $approvedAtDhaka }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Expected Delivery :</td>
                        <td class="dv">{{ $order->expected_delivery_date?->format('d M Y') ?? '—' }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Source :</td>
                        <td class="dv">{{ $order->fulfillment_source->label() }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Sales Executive :</td>
                        <td class="dv">{{ $order->salesManager?->name ?? '—' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- 4. Items Table (Modern, clean horizontal dividers, no empty rows) --}}
    <table class="items-table">
        <thead>
            <tr>
                <th class="col-num">#</th>
                <th class="col-item">Item</th>
                <th class="col-qty">Qty</th>
                <th class="col-price">Unit Price</th>
                <th class="col-amt">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $idx => $item)
                @php
                    $mName = trim((string) ($item->model_name_snapshot ?? ''));
                    $mCode = trim((string) ($item->model_code_snapshot ?? ''));
                    $showCode = $mCode !== '' && mb_strtolower($mCode) !== mb_strtolower($mName);

                    $specs = [];
                    if (filled($item->wood_type)) {
                        $specs[] = 'Wood: '.$item->wood_type;
                    }
                    if (filled($item->polish_color)) {
                        $specs[] = 'Color / Polish: '.$item->polish_color;
                    }
                    if ($item->displaySize()) {
                        $specs[] = 'Size: '.$item->displaySize();
                    }
                @endphp
                <tr>
                    <td class="col-num">{{ $idx + 1 }}</td>
                    <td class="col-item">
                        <span class="item-name">{{ $mName !== '' ? $mName : $mCode }}</span>
                        @if ($showCode)
                            <span class="item-code"> &middot; {{ $mCode }}</span>
                        @endif
                        @if (count($specs) > 0)
                            <div class="item-specs">{{ implode(' · ', $specs) }}</div>
                        @endif
                        @if (filled($item->custom_notes))
                            <div class="item-specs">Notes: {{ $item->custom_notes }}</div>
                        @endif
                    </td>
                    <td class="col-qty">{{ (int) $item->quantity }}</td>
                    <td class="col-price">{{ ErpMoney::format($item->unit_price) }}</td>
                    <td class="col-amt">{{ ErpMoney::format($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- 5. Bottom Row: QR Left + Totals Right --}}
    <table class="bottom-row">
        <tr>
            <td class="qr-col">
                @if (! $isDraft && $qrDataUri)
                    <img src="{{ $qrDataUri }}" alt="Order Tracking QR" class="qr-img">
                    <div class="qr-label">Scan to track your order &amp; payment</div>
                    <div class="qr-domain">{{ $shortTrackDomain }}</div>
                @elseif ($isDraft)
                    <div class="qr-domain">Draft Order Slip</div>
                    <div class="qr-label">Not a final approved invoice.<br>QR tracking activates upon approval.</div>
                @endif
            </td>
            <td class="totals-col">
                <table class="totals-table">
                    <tr>
                        <th>Sub-Total</th>
                        <td>{{ ErpMoney::format($order->sub_total) }}</td>
                    </tr>
                    @if ($discountVal > 0)
                        <tr>
                            <th>Discount</th>
                            <td>&minus; {{ ErpMoney::format($order->discount) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th>Delivery Charge</th>
                        <td>{{ ErpMoney::format($order->delivery_charge) }}</td>
                    </tr>
                    <tr class="totals-divider totals-grand">
                        <th>Grand Total</th>
                        <td>{{ ErpMoney::format($order->grand_total) }}</td>
                    </tr>
                    <tr>
                        <th>Advance Paid{{ $advanceMethodLabel ? " ({$advanceMethodLabel})" : '' }}</th>
                        <td>{{ ErpMoney::format($order->advance_paid) }}</td>
                    </tr>
                    @if ($dueCollectedVal > 0)
                        <tr>
                            <th>Due Collected</th>
                            <td>{{ ErpMoney::format($dueCollectedVal) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th>Total Paid</th>
                        <td>{{ ErpMoney::format($order->total_paid) }}</td>
                    </tr>
                </table>

                @if ($isAllPaid)
                    <table class="due-box-table is-paid">
                        <tr>
                            <td class="due-label">Payment Status</td>
                            <td class="paid-full-text">Paid in full &#10003;</td>
                        </tr>
                    </table>
                @else
                    <table class="due-box-table">
                        <tr>
                            <td class="due-label">Remaining Due</td>
                            <td class="due-val">{{ ErpMoney::format($order->due_amount) }}</td>
                        </tr>
                    </table>
                @endif
            </td>
        </tr>
    </table>

    {{-- 6, 7, 8. Signatures, Terms (2 columns) & Footer --}}
    <div class="closing-section">
        <table class="sig-table">
            <tr>
                <td class="sig-left">
                    <span class="sig-line">Receiver's Signature</span>
                </td>
                <td class="sig-right">
                    <span class="sig-line">Authorized Signature</span>
                </td>
            </tr>
        </table>

        @if ($termsCount > 0)
            <div class="terms-block">
                <div class="terms-heading">Terms &amp; Conditions</div>
                <table class="terms-grid">
                    <tr>
                        <td class="t-left">
                            @foreach ($termsLeft as $idx => $term)
                                <div class="term-item">{{ $idx + 1 }}. {{ $term }}</div>
                            @endforeach
                        </td>
                        <td class="t-right">
                            @foreach ($termsRight as $idx => $term)
                                <div class="term-item">{{ $idx + 1 }}. {{ $term }}</div>
                            @endforeach
                        </td>
                    </tr>
                </table>
            </div>
        @endif

        <div class="footer-bar">
            Thank you for choosing Rahima Enterprise. &middot; Phone: {{ $company['phones'] }}
        </div>
    </div>

</body>
</html>
