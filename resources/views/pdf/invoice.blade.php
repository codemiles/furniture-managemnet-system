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

    // Format company address cleanly so a single word like "Dhaka-1216" never wraps alone
    $companyAddressRaw = (string) ($company['address'] ?? '');
    $companyAddressLines = [$companyAddressRaw];
    if (preg_match('/^(.+?),\s*(Mirpur,\s*Dhaka.*)$/i', $companyAddressRaw, $am)) {
        $companyAddressLines = [trim($am[1]), trim($am[2])];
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

    $isPrintVersion = (bool) ($forPrint ?? false);
    $itemCount = $order->items->count();
    $isCompactList = $itemCount >= 4;
    $sigTopGap = $isCompactList ? '7mm' : '18mm';
    $sectionGap = $isCompactList ? '8pt' : '16pt';
    $itemRowPad = $isCompactList ? '4.5pt 8pt' : '9pt 8pt';
    $termsFontSize = $isCompactList ? '7.8pt' : '8.5pt';
    $qrSize = $isCompactList ? '24mm' : '28mm';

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
            font-size: 9pt;
            color: #1F2937;
            line-height: 1.5;
            margin: 0;
            padding: 0;
        }

        /* 1. Thin 4px deep warm wood brown accent bar across the very top */
        .top-accent {
            height: 4px;
            background-color: #7A4A2A;
            margin-bottom: 16pt;
        }

        /* 2 & 3. Header (Two columns, wider company info so address breaks naturally) */
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14pt;
        }
        .header-table > tbody > tr > td {
            vertical-align: top;
        }
        .brand-left {
            width: 64%;
            padding-right: 12pt;
        }
        .brand-inner {
            width: 100%;
            border-collapse: collapse;
        }
        .brand-inner td {
            vertical-align: top;
        }
        .logo-col {
            width: 21mm;
            padding-right: 9pt;
        }
        .logo-img {
            width: 19mm;
            height: auto;
        }
        .company-name {
            font-size: 15.5pt;
            font-weight: bold;
            color: #111827;
            letter-spacing: 0.5pt;
            line-height: 1.2;
            margin-bottom: 3pt;
        }
        .company-meta {
            font-size: 8.3pt;
            color: #6B7280;
            line-height: 1.5;
        }

        /* 4. Header Right Block with exact vertical gaps & padded status stamp */
        .brand-right {
            width: 36%;
            text-align: right;
        }
        .doc-title {
            font-weight: bold;
            color: #7A4A2A;
            line-height: 1.1;
            margin-bottom: 4pt;
            white-space: nowrap;
        }
        .doc-number {
            font-size: 10.5pt;
            font-weight: bold;
            color: #1F2937;
            line-height: 1.25;
            margin-bottom: 2pt;
        }
        .doc-date {
            font-size: 8.5pt;
            color: #6B7280;
            line-height: 1.3;
            margin-bottom: 6pt;
        }
        .pill-table {
            margin-left: auto;
            border-collapse: separate;
        }
        .pill-cell {
            padding: 3pt 8pt;
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            border-radius: 4px;
            line-height: 1.1;
            white-space: nowrap;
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
            margin: 0 0 16pt 0;
        }

        /* 6 & 7. Info Section: BILLED TO & ORDER DETAILS start on exact same top baseline */
        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: {{ $sectionGap }};
        }
        .info-table > tbody > tr > td {
            vertical-align: top;
            padding: 0;
        }
        .billed-col {
            width: 54%;
            padding-right: 16pt !important;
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
            line-height: 1.2;
            margin-bottom: 4pt;
        }
        .cust-name {
            font-size: 12pt;
            font-weight: bold;
            color: #111827;
            line-height: 1.35;
            margin-top: 0;
            margin-bottom: 2pt;
        }
        .cust-line {
            font-size: 9pt;
            color: #6B7280;
            line-height: 1.5;
            margin-bottom: 2pt;
        }
        .details-kv {
            width: 100%;
            border-collapse: collapse;
        }
        .details-kv td {
            font-size: 8.6pt;
            line-height: 1.5;
            vertical-align: top;
        }
        .details-kv td.dk {
            color: #6B7280;
            text-align: right;
            padding: 1.5pt 12pt 1.5pt 0;
            white-space: nowrap;
            width: 46%;
        }
        .details-kv td.dv {
            color: #1F2937;
            font-weight: bold;
            text-align: left;
            padding: 1.5pt 0 1.5pt 0;
            width: 54%;
        }

        /* 8. Items Table: header alignment strictly matches value alignment */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: {{ $sectionGap }};
        }
        .items-table th {
            background-color: #F3F4F6;
            color: #6B7280;
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            text-transform: uppercase;
            padding: 7pt 8pt;
            border-bottom: 1px solid #E5E7EB;
        }
        .items-table td {
            padding: {{ $itemRowPad }};
            border-bottom: 1px solid #E5E7EB;
            vertical-align: top;
            font-size: 8.8pt;
            color: #1F2937;
            line-height: 1.45;
        }
        .col-num { width: 6%; text-align: left; color: #6B7280; }
        .col-item { width: 49%; text-align: left; }
        .col-qty { width: 9%; text-align: center; }
        .col-price { width: 18%; text-align: right; white-space: nowrap; }
        .col-amt { width: 18%; text-align: right; white-space: nowrap; }
        .items-table td.col-amt {
            font-weight: bold;
            color: #111827;
        }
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
            font-size: 8pt;
            color: #6B7280;
            margin-top: 2pt;
            line-height: 1.5;
        }

        /* 9. Bottom Row: QR Left (55%) + Compact Totals Right (45%) */
        .bottom-row {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: {{ $sectionGap }};
        }
        .bottom-row > tbody > tr > td {
            vertical-align: top;
        }
        .qr-col {
            width: 55%;
            padding-right: 16pt;
            padding-top: 2pt;
        }
        .qr-img {
            width: {{ $qrSize }};
            height: {{ $qrSize }};
        }
        .qr-label {
            font-size: 8.2pt;
            color: #6B7280;
            line-height: 1.5;
            margin-top: 6pt;
        }
        .qr-domain {
            font-size: 8.2pt;
            font-weight: bold;
            color: #374151;
            line-height: 1.4;
            margin-top: 1pt;
        }
        .totals-col {
            width: 45%;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }
        .totals-table th,
        .totals-table td {
            padding: 3.5pt 0;
            font-size: 8.8pt;
            line-height: 1.4;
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
            padding-top: 6pt;
        }
        .totals-grand th,
        .totals-grand td {
            font-weight: bold;
            color: #111827;
            font-size: 9.5pt;
            padding-bottom: 6pt;
        }
        .due-box-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8pt;
        }
        .due-box-table td {
            padding: 8pt 10pt;
            background-color: #FAF5F0;
            vertical-align: middle;
        }
        .due-box-table td.due-label {
            border-left: 3px solid #7A4A2A;
            font-size: 8pt;
            font-weight: bold;
            letter-spacing: 0.7pt;
            text-transform: uppercase;
            color: #7A4A2A;
            text-align: left;
        }
        .due-box-table td.due-val {
            font-size: 13pt;
            font-weight: bold;
            color: #7A4A2A;
            text-align: right;
            white-space: nowrap;
        }
        .due-box-table.is-paid td {
            background-color: #F0FDF4;
        }
        .due-box-table.is-paid td.due-label {
            border-left: 3px solid #15803D;
            color: #15803D;
        }
        .due-box-table.is-paid td.paid-full-text {
            font-size: 10.5pt;
            font-weight: bold;
            color: #15803D;
            text-align: right;
            white-space: nowrap;
        }

        /* 12 & 13. Signatures (~60mm wide, ~18mm signing space) & Terms (hanging indent) */
        .closing-section {
            page-break-inside: avoid;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: {{ $sigTopGap }};
            margin-bottom: 12pt;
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
        .sig-inner {
            width: 60mm;
            border-collapse: collapse;
        }
        .sig-inner-right {
            width: 60mm;
            border-collapse: collapse;
            margin-left: auto;
        }
        .sig-line-cell {
            border-top: 1px solid #D1D5DB;
            padding-top: 5pt;
            text-align: center;
            font-size: 8.2pt;
            color: #6B7280;
        }

        .computer-gen-note {
            text-align: center;
            font-size: 8.2pt;
            color: #6B7280;
            margin-top: 10pt;
            margin-bottom: 12pt;
            line-height: 1.45;
        }

        .terms-block {
            border-top: 1px solid #E5E7EB;
            padding-top: 12pt;
            margin-bottom: 14pt;
        }
        .terms-heading {
            font-size: 8pt;
            font-weight: bold;
            color: #374151;
            text-transform: uppercase;
            letter-spacing: 0.7pt;
            margin-bottom: 6pt;
        }
        .terms-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .terms-grid > tbody > tr > td {
            width: 50%;
            vertical-align: top;
        }
        .terms-grid > tbody > tr > td.t-left {
            padding-right: 12pt;
        }
        .terms-grid > tbody > tr > td.t-right {
            padding-left: 12pt;
        }
        .term-row-table {
            width: 100%;
            border-collapse: collapse;
        }
        .term-row-table td {
            vertical-align: top;
            font-size: {{ $termsFontSize }};
            color: #4B5563;
            line-height: 1.45;
            padding-bottom: 3pt;
        }
        .term-num {
            width: 14pt;
            white-space: nowrap;
            color: #6B7280;
        }

        .footer-bar {
            border-top: 1px solid #E5E7EB;
            padding-top: 10pt;
            text-align: center;
            font-size: 8pt;
            color: #6B7280;
            line-height: 1.5;
        }
    </style>
</head>
<body>

    {{-- 1. Top 4px Brand Accent Bar --}}
    <div class="top-accent"></div>

    {{-- 2, 3, 4. Header --}}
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
                                @foreach ($companyAddressLines as $addrLine)
                                    {{ $addrLine }}<br>
                                @endforeach
                                Phone: {{ $company['phones'] }}
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
            <td class="brand-right">
                <div class="doc-title" style="font-size: {{ $titleFontSize }}; letter-spacing: {{ $titleLetterSpacing }};">{{ $documentTitle }}</div>
                <div class="doc-number">{{ $displayInvoiceNo }}</div>
                <div class="doc-date">Date: {{ $invoiceDateDhaka }}</div>
                @if (! $isDraft)
                    <table class="pill-table">
                        <tr>
                            <td class="pill-cell {{ $pillClass }}">{{ $pillText }}</td>
                        </tr>
                    </table>
                @endif
            </td>
        </tr>
    </table>

    <hr class="divider">

    {{-- 6 & 7. Info Section: BILLED TO (left) & ORDER DETAILS (right, exact same top baseline & 4pt gap) --}}
    <table class="info-table">
        <tr>
            <td class="billed-col">
                <div class="section-eyebrow">Billed To</div>
                <div class="cust-name">{{ $order->customer->full_name }}</div>
                <div class="cust-line">ID: {{ $order->customer->customer_code }} &middot; {{ $phonesDisplay }}</div>
                <div class="cust-line">{{ $displayAddressInline }}</div>
            </td>
            <td class="details-col">
                <div class="section-eyebrow" style="text-align: right;">Order Details</div>
                <table class="details-kv">
                    <tr>
                        <td class="dk">Approved</td>
                        <td class="dv">{{ $approvedAtDhaka }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Expected Delivery</td>
                        <td class="dv">{{ $order->expected_delivery_date?->format('d M Y') ?? '—' }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Source</td>
                        <td class="dv">{{ $order->fulfillment_source->label() }}</td>
                    </tr>
                    <tr>
                        <td class="dk">Sales Executive</td>
                        <td class="dv">{{ $order->salesManager?->name ?? '—' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- 8. Items Table --}}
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

    @if (filled($order->invoice_note))
        <div style="margin: 8pt 0 6pt; padding: 6pt 9pt; border: 0.75pt solid #e5e7eb; border-left: 2.5pt solid #b45309; background: #fffbeb; font-size: 8.5pt; line-height: 1.45; color: #374151;">
            <strong style="color: #78350f;">Note:</strong> {{ trim((string) $order->invoice_note) }}
        </div>
    @endif

    {{-- 9. Bottom Row: QR Left (55%) + Totals Right (45%) --}}
    <table class="bottom-row">
        <tr>
            <td class="qr-col">
                @if (! $isDraft && $qrDataUri)
                    <img src="{{ $qrDataUri }}" alt="Order Tracking QR" class="qr-img">
                    <div class="qr-label">Scan to track your order &amp; payment</div>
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
                    @if ((float) ($order->mattress_price ?? 0) > 0)
                        <tr>
                            <th>Mattress</th>
                            <td>{{ ErpMoney::format($order->mattress_price) }}</td>
                        </tr>
                    @endif
                    @if (! $order->isDeliveryNotDecided())
                        <tr>
                            <th>Delivery Charge</th>
                            <td>{{ $order->isFreeDelivery() ? 'Free' : ErpMoney::format($order->delivery_charge) }}</td>
                        </tr>
                    @endif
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

    {{-- Signatures (Print version only) or Computer-generated note (Online version) --}}
    <div class="closing-section">
        @if ($isPrintVersion)
            <table class="sig-table">
                <tr>
                    <td class="sig-left">
                        <table class="sig-inner">
                            <tr>
                                <td class="sig-line-cell">Receiver's Signature</td>
                            </tr>
                        </table>
                    </td>
                    <td class="sig-right">
                        <table class="sig-inner-right">
                            <tr>
                                <td class="sig-line-cell">Authorized Signature</td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        @else
            <div class="computer-gen-note">
                This is a computer-generated invoice and does not require a signature.
            </div>
        @endif

        @if ($termsCount > 0)
            <div class="terms-block">
                <div class="terms-heading">Terms &amp; Conditions</div>
                <table class="terms-grid">
                    <tr>
                        <td class="t-left">
                            <table class="term-row-table">
                                @foreach ($termsLeft as $idx => $term)
                                    <tr>
                                        <td class="term-num">{{ $idx + 1 }}.</td>
                                        <td>{{ $term }}</td>
                                    </tr>
                                @endforeach
                            </table>
                        </td>
                        <td class="t-right">
                            <table class="term-row-table">
                                @foreach ($termsRight as $idx => $term)
                                    <tr>
                                        <td class="term-num">{{ $idx + 1 }}.</td>
                                        <td>{{ $term }}</td>
                                    </tr>
                                @endforeach
                            </table>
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
