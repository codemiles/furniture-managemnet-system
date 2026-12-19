@php
    use App\Enums\AttachmentType;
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
    $stampClass = match ($paymentStatus) {
        PaymentStatus::AllPaid => 'stamp-paid',
        PaymentStatus::PartialPaid => 'stamp-partial',
        PaymentStatus::Forfeited => 'stamp-forfeited',
        default => 'stamp-unpaid',
    };
    $stampText = strtoupper($paymentStatus->label());

    $itemCount = $order->items->count();
    // Minimum visual height inside the items table so short 1-item memos keep the classic printed memo look while staying on 1 A4 page
    $spacerHeightMm = match (true) {
        $itemCount <= 1 => 46,
        $itemCount === 2 => 30,
        $itemCount === 3 => 16,
        default => 0,
    };

    $discountVal = (float) $order->discount;
    $dueCollectedVal = (float) ($dueCollected ?? 0);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $documentTitle }} — {{ $displayInvoiceNo }}</title>
    <style>
        body {
            font-family: notosansbengali, sans-serif;
            font-size: 9.5pt;
            color: #171717;
            line-height: 1.38;
            margin: 0;
            padding: 0;
        }

        /* 1. Double-line rectangular memo frame (~8mm from paper edge via mPDF margins) */
        .frame-outer {
            border: 1.5pt solid #262626;
            padding: 2.5px;
        }
        .frame-inner {
            border: 0.5pt solid #525252;
            padding: 10px 12px 10px 12px;
        }

        /* 2. Header */
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            vertical-align: middle;
        }
        .logo-cell {
            width: 24%;
            text-align: center;
            padding-right: 8px;
        }
        .logo-img {
            width: 28mm;
            height: auto;
        }
        .logo-caption {
            font-size: 6.5pt;
            font-weight: bold;
            letter-spacing: 0.4px;
            color: #262626;
            margin-top: 2px;
        }
        .brand-cell {
            width: 76%;
            text-align: center;
        }
        .company-title {
            font-size: 21pt;
            font-weight: bold;
            color: #111111;
            letter-spacing: 0.8px;
            line-height: 1.1;
            margin: 0;
        }
        .company-tagline {
            font-size: 9.5pt;
            font-weight: bold;
            color: #262626;
            margin-top: 2px;
        }
        .company-address {
            font-size: 8.8pt;
            color: #333333;
            margin-top: 2px;
        }
        .company-phones {
            font-size: 9pt;
            font-weight: bold;
            color: #1f1f1f;
            margin-top: 2px;
        }
        .header-divider {
            border: 0;
            border-top: 1.2pt solid #262626;
            margin: 8px 0 7px 0;
        }

        /* 3. Title Row + 11. Status Stamp */
        .title-row {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 8px;
        }
        .title-row td {
            vertical-align: middle;
        }
        .doc-no {
            font-size: 9.5pt;
            font-weight: bold;
            color: #171717;
        }
        .doc-title {
            font-size: 12pt;
            font-weight: bold;
            letter-spacing: 1px;
            color: #111111;
            text-align: center;
        }
        .doc-date {
            font-size: 9pt;
            color: #262626;
            text-align: right;
        }
        .stamp-wrap {
            text-align: center;
            margin-top: 3px;
        }
        .stamp {
            display: inline-block;
            padding: 1.5px 7px;
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 0.9px;
            border-radius: 2px;
            background: transparent;
        }
        .stamp-paid {
            border: 1.4pt solid #15803d;
            color: #15803d;
        }
        .stamp-partial {
            border: 1.2pt solid #92400e;
            color: #92400e;
        }
        .stamp-forfeited,
        .stamp-unpaid {
            border: 1pt solid #525252;
            color: #525252;
        }

        /* 4. Customer Block + Order Meta Box */
        .meta-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 9px;
        }
        .meta-grid > tbody > tr > td {
            vertical-align: top;
        }
        .cust-col {
            width: 60%;
            padding-right: 10px;
        }
        .cust-table {
            width: 100%;
            border-collapse: collapse;
        }
        .cust-table td {
            padding: 3px 0;
            vertical-align: bottom;
            font-size: 9pt;
        }
        .cust-label {
            width: 64px;
            font-weight: bold;
            color: #262626;
            white-space: nowrap;
        }
        .cust-val {
            border-bottom: 0.6pt dotted #525252;
            padding-left: 4px;
            color: #111111;
        }
        .cust-id-tag {
            font-size: 8pt;
            font-weight: normal;
            color: #525252;
        }
        .order-meta-col {
            width: 40%;
        }
        .order-meta-box {
            width: 100%;
            border: 0.6pt solid #525252;
            border-collapse: collapse;
            font-size: 8.2pt;
        }
        .order-meta-box td {
            padding: 3px 6px;
            border-bottom: 0.4pt solid #d4d4d4;
        }
        .order-meta-box tr:last-child td {
            border-bottom: 0;
        }
        .om-k {
            color: #525252;
            width: 44%;
        }
        .om-v {
            color: #171717;
            font-weight: bold;
            text-align: right;
        }

        /* 5. Items Table (Full Grid Lines like Printed Memo) */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .items-table th,
        .items-table td {
            border: 0.65pt solid #333333;
            padding: 5.5px 6px;
            vertical-align: top;
        }
        .items-table th {
            background-color: #ededed;
            font-size: 8.5pt;
            font-weight: bold;
            color: #171717;
            text-align: left;
        }
        .items-table td {
            font-size: 8.8pt;
        }
        .col-sl { width: 6%; text-align: center; }
        .col-desc { width: 50%; }
        .col-qty { width: 10%; text-align: center; }
        .col-unit { width: 16%; text-align: right; }
        .col-amt { width: 18%; text-align: right; }
        .item-title {
            font-weight: bold;
            color: #111111;
        }
        .item-code {
            font-weight: normal;
            color: #525252;
            font-size: 8pt;
        }
        .item-specs {
            font-size: 7.8pt;
            color: #404040;
            margin-top: 2px;
        }
        .spacer-row td {
            border-top: 0;
            border-bottom: 0;
            padding: 0;
        }
        .items-total-row td {
            font-weight: bold;
            font-size: 9.2pt;
            background-color: #f5f5f5;
            border-top: 0.9pt solid #262626;
        }

        /* 6 & 8. Bottom Split: QR Left + Totals Right */
        .bottom-split {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .bottom-split > tbody > tr > td {
            vertical-align: top;
        }
        .qr-col {
            width: 44%;
            padding-right: 12px;
            text-align: center;
        }
        .qr-card {
            border: 0.6pt solid #737373;
            padding: 8px 8px 7px 8px;
            text-align: center;
        }
        .qr-img {
            width: 25mm;
            height: 25mm;
        }
        .qr-caption {
            font-size: 8pt;
            font-weight: bold;
            color: #262626;
            margin-top: 6px;
        }
        .qr-domain {
            font-size: 7.5pt;
            color: #525252;
            margin-top: 2px;
        }
        .totals-col {
            width: 56%;
        }
        .totals-box {
            width: 100%;
            border: 0.75pt solid #333333;
            border-collapse: collapse;
        }
        .totals-box th,
        .totals-box td {
            padding: 4.5px 7px;
            border-bottom: 0.5pt solid #d4d4d4;
            font-size: 8.8pt;
        }
        .totals-box th {
            text-align: left;
            font-weight: normal;
            color: #333333;
        }
        .totals-box td {
            text-align: right;
            color: #171717;
            white-space: nowrap;
        }
        .totals-grand th,
        .totals-grand td {
            border-top: 0.9pt solid #262626;
            border-bottom: 0.9pt solid #262626;
            background-color: #f5f5f5;
            font-weight: bold;
            color: #111111;
            font-size: 9.2pt;
        }
        .totals-due th,
        .totals-due td {
            border-top: 0.9pt solid #262626;
            border-bottom: 0;
            background-color: #f5f5f5;
            font-weight: bold;
            color: #111111;
            font-size: 10pt;
        }

        /* 9 & 10. Signatures + Terms & Conditions (kept together on last page) */
        .closing-block {
            page-break-inside: avoid;
            margin-top: 8px;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 18px;
            margin-bottom: 10px;
        }
        .sig-table td {
            width: 50%;
            vertical-align: bottom;
        }
        .sig-left {
            text-align: left;
            padding-right: 24px;
        }
        .sig-right {
            text-align: right;
            padding-left: 24px;
        }
        .sig-line {
            display: inline-block;
            width: 155px;
            border-top: 0.8pt solid #262626;
            padding-top: 3px;
            text-align: center;
            font-size: 8.5pt;
            font-weight: bold;
            color: #262626;
        }
        .terms-box {
            border-top: 0.6pt solid #737373;
            padding-top: 6px;
            margin-top: 4px;
        }
        .terms-title {
            font-size: 8pt;
            font-weight: bold;
            color: #171717;
            margin-bottom: 3px;
        }
        .terms-list {
            margin: 0;
            padding-left: 14px;
            font-size: 7.4pt;
            line-height: 1.35;
            color: #333333;
        }
        .terms-list li {
            margin-bottom: 1px;
        }
    </style>
</head>
<body>
<div class="frame-outer">
    <div class="frame-inner">

        {{-- 2. HEADER --}}
        <table class="header-table">
            <tr>
                <td class="logo-cell">
                    @if ($logoDataUri)
                        <img src="{{ $logoDataUri }}" alt="{{ $company['name'] }}" class="logo-img"><br>
                    @endif
                    <div class="logo-caption">{{ strtoupper($company['name']) }}</div>
                </td>
                <td class="brand-cell">
                    <div class="company-title">{{ strtoupper($company['name']) }}</div>
                    <div class="company-tagline">{{ $company['tagline'] }}</div>
                    <div class="company-address">{{ $company['address'] }}</div>
                    <div class="company-phones">Phone: {{ $company['phones'] }}</div>
                </td>
            </tr>
        </table>

        <hr class="header-divider">

        {{-- 3. TITLE ROW + 11. STATUS STAMP --}}
        <table class="title-row">
            <tr>
                <td style="width: 30%;" class="doc-no">No: {{ $displayInvoiceNo }}</td>
                <td style="width: 40%;">
                    <div class="doc-title">{{ $documentTitle }}</div>
                    @if (! $isDraft)
                        <div class="stamp-wrap">
                            <span class="stamp {{ $stampClass }}">{{ $stampText }}</span>
                        </div>
                    @endif
                </td>
                <td style="width: 30%;" class="doc-date">Date: {{ $invoiceDateDhaka }}</td>
            </tr>
        </table>

        {{-- 4. CUSTOMER BLOCK (Dotted Underline) + ORDER DETAILS BOX --}}
        <table class="meta-grid">
            <tr>
                <td class="cust-col">
                    <table class="cust-table">
                        <tr>
                            <td class="cust-label">Name:</td>
                            <td class="cust-val">
                                <strong>{{ $order->customer->full_name }}</strong>
                                <span class="cust-id-tag">({{ $order->customer->customer_code }})</span>
                            </td>
                        </tr>
                        <tr>
                            <td class="cust-label">Address:</td>
                            <td class="cust-val">{{ $displayAddressInline }}</td>
                        </tr>
                        <tr>
                            <td class="cust-label">Phone No:</td>
                            <td class="cust-val">{{ $phonesDisplay }}</td>
                        </tr>
                    </table>
                </td>
                <td class="order-meta-col">
                    <table class="order-meta-box">
                        <tr>
                            <td class="om-k">Approved</td>
                            <td class="om-v">{{ $approvedAtDhaka }}</td>
                        </tr>
                        <tr>
                            <td class="om-k">Expected Delivery</td>
                            <td class="om-v">{{ $order->expected_delivery_date?->format('d M Y') ?? '—' }}</td>
                        </tr>
                        <tr>
                            <td class="om-k">Source</td>
                            <td class="om-v">{{ $order->fulfillment_source->label() }}</td>
                        </tr>
                        <tr>
                            <td class="om-k">Sales Executive</td>
                            <td class="om-v">{{ $order->salesManager?->name ?? '—' }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        {{-- 5. ITEMS TABLE (Full Grid Lines) --}}
        <table class="items-table">
            <thead>
                <tr>
                    <th class="col-sl">SL</th>
                    <th class="col-desc">Description of Goods</th>
                    <th class="col-qty">Quantity</th>
                    <th class="col-unit">Unit Price</th>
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
                        <td class="col-sl">{{ $idx + 1 }}</td>
                        <td class="col-desc">
                            <span class="item-title">{{ $mName !== '' ? $mName : $mCode }}</span>
                            @if ($showCode)
                                <span class="item-code">({{ $mCode }})</span>
                            @endif
                            @if (count($specs) > 0)
                                <div class="item-specs">{{ implode(' · ', $specs) }}</div>
                            @endif
                            @if (filled($item->custom_notes))
                                <div class="item-specs">Notes: {{ $item->custom_notes }}</div>
                            @endif
                        </td>
                        <td class="col-qty">{{ (int) $item->quantity }}</td>
                        <td class="col-unit">{{ ErpMoney::format($item->unit_price) }}</td>
                        <td class="col-amt">{{ ErpMoney::format($item->line_total) }}</td>
                    </tr>
                @endforeach

                @if ($spacerHeightMm > 0)
                    <tr class="spacer-row">
                        <td style="height: {{ $spacerHeightMm }}mm;">&nbsp;</td>
                        <td>&nbsp;</td>
                        <td>&nbsp;</td>
                        <td>&nbsp;</td>
                        <td>&nbsp;</td>
                    </tr>
                @endif

                <tr class="items-total-row">
                    <td colspan="4" style="text-align: right;">Total</td>
                    <td class="col-amt">{{ ErpMoney::format($order->sub_total) }}</td>
                </tr>
            </tbody>
        </table>

        {{-- 6. TOTALS (Right) + 8. QR (Left) --}}
        <table class="bottom-split">
            <tr>
                <td class="qr-col">
                    @if (! $isDraft && $qrDataUri)
                        <div class="qr-card">
                            <img src="{{ $qrDataUri }}" alt="Order Tracking QR" class="qr-img">
                            <div class="qr-caption">Scan to track your order &amp; payment</div>
                            <div class="qr-domain">{{ $shortTrackDomain }}</div>
                        </div>
                    @elseif ($isDraft)
                        <div class="qr-card">
                            <div class="qr-caption">Draft Order Slip</div>
                            <div class="qr-domain">Not a final approved invoice.<br>QR tracking activates upon approval.</div>
                        </div>
                    @endif
                </td>
                <td class="totals-col">
                    <table class="totals-box">
                        <tr>
                            <th>Sub-Total</th>
                            <td>{{ ErpMoney::format($order->sub_total) }}</td>
                        </tr>
                        @if ($discountVal > 0)
                            <tr>
                                <th>Discount</th>
                                <td>− {{ ErpMoney::format($order->discount) }}</td>
                            </tr>
                        @endif
                        <tr>
                            <th>Delivery Charge</th>
                            <td>{{ ErpMoney::format($order->delivery_charge) }}</td>
                        </tr>
                        <tr class="totals-grand">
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
                        <tr class="totals-due">
                            <th>Remaining Due</th>
                            <td>{{ ErpMoney::format($order->due_amount) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        {{-- 9. SIGNATURES + 10. TERMS & CONDITIONS --}}
        <div class="closing-block">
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

            @if (count($terms) > 0)
                <div class="terms-box">
                    <div class="terms-title">Terms &amp; Conditions</div>
                    <ol class="terms-list">
                        @foreach ($terms as $term)
                            <li>{{ $term }}</li>
                        @endforeach
                    </ol>
                </div>
            @endif
        </div>

    </div>
</div>
</body>
</html>
