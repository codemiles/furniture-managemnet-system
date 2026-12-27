<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Draft Order Slip - {{ $order->invoice_no }}</title>
    <style>
        body { font-family: notosansbengali, dejavusans, sans-serif; font-size: 12px; color: #1f2937; margin: 12px; }
        .header { border-bottom: 2px solid #b45309; padding-bottom: 12px; margin-bottom: 16px; }
        .title { font-size: 18px; font-weight: bold; color: #b45309; }
        .badge { display: inline-block; padding: 3px 8px; background: #fef3c7; color: #92400e; font-size: 11px; font-weight: bold; border-radius: 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 7px; text-align: left; }
        th { background: #f3f4f6; font-weight: bold; }
        .text-right { text-align: right; }
        .summary { width: 45%; margin-left: auto; margin-top: 14px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="title">{{ config('erp.company_name') }} — DRAFT ORDER SLIP</div>
        <div>Not an approved tax/final invoice | Reference: <strong>{{ $order->invoice_no }}</strong> | Status: <span class="badge">{{ $order->internal_status->label() }}</span></div>
    </div>

    <table>
        <tr>
            <td><strong>Customer ID:</strong> {{ $order->customer->customer_code }}</td>
            <td><strong>Name:</strong> {{ $order->customer->full_name }}</td>
            <td><strong>Phone:</strong> {{ $order->customer->primary_phone }}</td>
        </tr>
        <tr>
            @php
                $legacyAddress = collect([
                    $order->customer->street_address,
                    $order->customer->area_thana,
                    $order->customer->district,
                ])->filter()->implode(', ');
                $displayLocation = $order->delivery_location ?: $legacyAddress;
            @endphp
            <td colspan="2"><strong>Delivery Location:</strong> {{ $displayLocation ?: '—' }}</td>
            <td><strong>Expected Delivery:</strong> {{ $order->expected_delivery_date->format('d M Y') }}</td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Model</th>
                <th>Wood &amp; Polish</th>
                <th class="text-right">Qty</th>
                <th class="text-right">Unit Price</th>
                <th class="text-right">Line Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>{{ $item->model_code_snapshot }} — {{ $item->model_name_snapshot }}</td>
                    <td>
                        {{ $item->wood_type ?: '—' }} / {{ $item->polish_color ?: '—' }}
                        @if ($item->displaySize())
                            <br><small>Size: {{ $item->displaySize() }}</small>
                        @endif
                        @if ($item->custom_notes)
                            <br><small>{{ $item->custom_notes }}</small>
                        @endif
                    </td>
                    <td class="text-right">{{ $item->quantity }}</td>
                    <td class="text-right">BDT {{ number_format((float) $item->unit_price, 2) }}</td>
                    <td class="text-right">BDT {{ number_format((float) $item->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary">
        <tr><td>Sub-Total</td><td class="text-right">BDT {{ number_format((float) $order->sub_total, 2) }}</td></tr>
        <tr><td>Discount</td><td class="text-right">BDT {{ number_format((float) $order->discount, 2) }}</td></tr>
        @if (! $order->isDeliveryNotDecided())
            <tr><td>Delivery Charge</td><td class="text-right">{{ $order->isFreeDelivery() ? 'Free' : 'BDT '.number_format((float) $order->delivery_charge, 2) }}</td></tr>
        @endif
        <tr><th>Grand Total</th><th class="text-right">BDT {{ number_format((float) $order->grand_total, 2) }}</th></tr>
        <tr><td>Advance Paid</td><td class="text-right">BDT {{ number_format((float) $order->advance_paid, 2) }}</td></tr>
        <tr><th>Due Amount</th><th class="text-right">BDT {{ number_format((float) $order->due_amount, 2) }}</th></tr>
    </table>
</body>
</html>
