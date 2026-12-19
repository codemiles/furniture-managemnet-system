<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Track Your Order — {{ config('erp.company_name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700&display=swap" rel="stylesheet" />
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        body { font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", "Nirmala UI", "Noto Sans Bengali", "Bangla Sangam MN", "Kohinoor Bangla", "Vrinda", Roboto, sans-serif; }
    </style>
</head>
<body class="min-h-screen bg-stone-50 text-stone-800 antialiased">
    <header class="border-b border-stone-200/80 bg-white/90 backdrop-blur">
        <div class="mx-auto flex max-w-3xl items-center justify-between px-4 py-4">
            <a href="{{ url('/') }}" class="flex items-center gap-3">
                @if (file_exists(public_path('images/logo.jpg')))
                    <img src="{{ asset('images/logo.jpg') }}" alt="{{ config('erp.company_name') }}" width="36" height="36" class="h-9 w-9 rounded-lg border border-stone-200 object-cover">
                @endif
                <div>
                    <div class="text-sm font-semibold tracking-tight text-stone-900">{{ config('erp.company_name') }}</div>
                    <div class="text-xs text-stone-500">Order Status Tracker</div>
                </div>
            </a>
            <a href="{{ url('/track-order') }}" class="text-xs font-medium text-stone-500 transition hover:text-stone-900">
                New Search
            </a>
        </div>
    </header>

    <main class="mx-auto max-w-3xl px-4 py-10">
        {{-- Search Box --}}
        <section class="rounded-2xl border border-stone-200/80 bg-white p-6 sm:p-8 shadow-sm">
            <h1 class="text-lg font-semibold tracking-tight text-stone-900">Track Your Furniture Order</h1>
            <p class="mt-1 text-sm text-stone-500">
                Enter your <span class="font-medium text-stone-700">Customer ID</span> (CUST-XXXX),
                <span class="font-medium text-stone-700">Invoice No</span> (INV-XXXX), or
                <span class="font-medium text-stone-700">Phone</span> (01XXXXXXXXX).
            </p>

            <form method="GET" action="{{ route('tracking.index') }}" class="mt-5 flex flex-col gap-2.5 sm:flex-row">
                <input
                    type="text"
                    name="q"
                    value="{{ preg_match('/^01[0-9]{9}$/', $query ?? '') ? '' : ($query ?? '') }}"
                    placeholder="CUST-0001, INV-0001, or 01XXXXXXXXX"
                    required
                    class="w-full rounded-xl border border-stone-200 bg-stone-50/50 px-4 py-3 text-base sm:py-2.5 sm:text-sm text-stone-900 placeholder-stone-400 focus:border-stone-400 focus:bg-white focus:outline-none"
                >
                <button
                    type="submit"
                    class="w-full sm:w-auto shrink-0 cursor-pointer rounded-xl bg-stone-900 px-6 py-3 sm:py-2.5 text-sm font-medium text-white transition hover:bg-stone-800"
                >
                    Check Status
                </button>
            </form>
        </section>

        @if ($mode === 'rate_limited')
            <div class="mt-6 rounded-2xl border border-red-200 bg-red-50/80 p-5 text-sm text-red-800">
                <span class="font-semibold">Too many searches.</span> Please wait a minute and try again (limit: 10 searches per minute).
            </div>
        @elseif ($mode === 'invalid_token')
            <div class="mt-6 rounded-2xl border border-red-200 bg-red-50/80 p-5 text-sm text-red-800">
                <span class="font-semibold">Invalid tracking link.</span> Please verify the QR code on your invoice or use the search box above.
            </div>
        @elseif ($mode === 'tier1')
            <section class="mt-6 space-y-4">
                @if (count($results) === 0)
                    <div class="rounded-2xl border border-stone-200/80 bg-white p-8 text-center text-sm text-stone-500">
                        No orders matched <span class="font-medium text-stone-800">{{ $query }}</span>. Please check your Customer ID, Invoice No, or Phone.
                    </div>
                @else
                    @foreach ($results as $item)
                        <div class="rounded-2xl border border-stone-200/80 bg-white p-6 sm:p-8 shadow-sm">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-stone-100 pb-5">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-wider text-stone-400">Invoice &amp; Customer ID</div>
                                    <div class="mt-0.5 text-lg font-semibold tracking-tight text-stone-900">{{ $item['invoice_no'] }} &middot; {{ $item['customer_code'] }}</div>
                                </div>
                                <div class="text-right">
                                    <div class="text-xs text-stone-400">Expected Delivery</div>
                                    <div class="mt-0.5 text-sm font-semibold text-stone-800">{{ $item['expected_delivery_date'] }}</div>
                                </div>
                            </div>

                            {{-- 4-Stage Customer Stepper --}}
                            @if ($item['is_cancelled'])
                                <div class="mt-5 rounded-xl border border-red-200 bg-red-50/70 px-4 py-3 text-sm font-medium text-red-800">
                                    Status: Order Cancelled
                                </div>
                            @elseif ($item['is_servicing'])
                                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-sm font-medium text-amber-900">
                                    Status: Servicing In Progress
                                </div>
                            @else
                                @php
                                    $steps = [
                                        1 => 'Production Processing',
                                        2 => 'Polish Processing',
                                        3 => 'Ready to Delivery',
                                        4 => 'Delivered',
                                    ];
                                    $currentStep = $item['public_step_index'];
                                @endphp
                                <div class="mt-5 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                                    @foreach ($steps as $idx => $label)
                                        @php $active = $currentStep >= $idx; @endphp
                                        <div class="rounded-xl border p-3.5 text-center text-xs transition {{ $active ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900 font-semibold' : 'border-stone-100 bg-stone-50/60 text-stone-400' }}">
                                            <div class="text-[11px] uppercase tracking-wider opacity-75">Step {{ $idx }}</div>
                                            <div class="mt-1">{{ $label }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            <div class="mt-6">
                                <div class="text-xs font-medium uppercase tracking-wider text-stone-400">Ordered Models</div>
                                <ul class="mt-2 divide-y divide-stone-100 text-sm">
                                    @foreach ($item['items'] as $line)
                                        <li class="flex items-center justify-between py-2">
                                            <span class="font-medium text-stone-800">{{ $line['model_name'] }}</span>
                                            <span class="text-stone-500">Qty: {{ $line['quantity'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>

                            <p class="mt-5 border-t border-stone-100 pt-4 text-xs text-stone-400">
                                Private billing details and invoice download are only visible via the QR code or WhatsApp link sent to you.
                            </p>
                        </div>
                    @endforeach
                @endif
            </section>
        @elseif ($mode === 'tier2' && isset($order))
            <section class="mt-6 space-y-5">
                <div class="rounded-2xl border border-stone-200/80 bg-white p-6 sm:p-8 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-4 border-b border-stone-100 pb-5">
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-stone-400">Private Order Summary</div>
                            <h2 class="mt-0.5 text-xl font-semibold tracking-tight text-stone-900">{{ $order->invoice_no }} &middot; {{ $order->customer->customer_code }}</h2>
                            @php
                                $tier2Location = $order->delivery_location ?: $order->customer->district;
                            @endphp
                            <div class="mt-1 text-sm text-stone-600">
                                {{ $order->customer->full_name }}@if ($tier2Location) &mdash; {{ $tier2Location }}@endif
                            </div>
                        </div>
                        <div class="text-right">
                            <span class="inline-block rounded-full border border-stone-200 bg-stone-100 px-3 py-1 text-xs font-semibold text-stone-800">
                                {{ $order->internal_status->publicLabel() }}
                            </span>
                            <div class="mt-2 text-xs text-stone-500">
                                Expected Delivery: <span class="font-semibold text-stone-800">{{ $order->expected_delivery_date->format('d M Y') }}</span>
                            </div>
                        </div>
                    </div>

                    {{-- 4-Stage Stepper --}}
                    @if ($order->internal_status === \App\Enums\OrderStatus::Cancelled)
                        <div class="mt-5 rounded-xl border border-red-200 bg-red-50/70 px-4 py-3 text-sm font-medium text-red-800">
                            Status: Order Cancelled
                        </div>
                    @elseif ($order->internal_status === \App\Enums\OrderStatus::ServicingRequired)
                        <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-sm font-medium text-amber-900">
                            Status: Servicing In Progress
                        </div>
                    @else
                        @php
                            $steps = [
                                1 => 'Production Processing',
                                2 => 'Polish Processing',
                                3 => 'Ready to Delivery',
                                4 => 'Delivered',
                            ];
                            $currentStep = $order->internal_status->publicStepIndex();
                        @endphp
                        <div class="mt-5 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                            @foreach ($steps as $idx => $label)
                                @php $active = $currentStep >= $idx; @endphp
                                <div class="rounded-xl border p-3.5 text-center text-xs {{ $active ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900 font-semibold' : 'border-stone-100 bg-stone-50/60 text-stone-400' }}">
                                    <div class="text-[11px] uppercase tracking-wider opacity-75">Step {{ $idx }}</div>
                                    <div class="mt-1">{{ $label }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Item Details --}}
                    <div class="mt-7">
                        <h3 class="text-xs font-medium uppercase tracking-wider text-stone-400">Item Details</h3>
                        <div class="mt-2.5 overflow-x-auto">
                            <table class="w-full border-collapse text-left text-sm">
                                <thead>
                                    <tr class="border-b border-stone-200 text-xs font-medium text-stone-400">
                                        <th class="py-2.5 pr-3">Model</th>
                                        <th class="py-2.5 pr-3">Wood &amp; Polish</th>
                                        <th class="py-2.5 pr-3 text-right">Qty</th>
                                        <th class="py-2.5 text-right">Amount</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-stone-100">
                                    @foreach ($order->items as $item)
                                        <tr>
                                            <td class="py-3 pr-3">
                                                <div class="font-medium text-stone-900">{{ $item->model_name_snapshot }}</div>
                                                <div class="text-xs text-stone-400">{{ $item->model_code_snapshot }}</div>
                                            </td>
                                            <td class="py-3 pr-3 text-xs text-stone-600">
                                                {{ $item->wood_type ?: 'Standard' }} / {{ $item->polish_color ?: 'Standard' }}
                                                @if ($item->displaySize())
                                                    <div class="mt-0.5 text-stone-500">Size: {{ $item->displaySize() }}</div>
                                                @endif
                                                @if ($item->custom_notes)
                                                    <div class="mt-0.5 text-stone-400">{{ $item->custom_notes }}</div>
                                                @endif
                                            </td>
                                            <td class="py-3 pr-3 text-right tabular-nums">{{ $item->quantity }}</td>
                                            <td class="py-3 text-right font-medium tabular-nums text-stone-900">BDT {{ number_format((float) $item->line_total, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- Polished Product Confirmation Photos (if shared) --}}
                    @if (isset($polishedPhotos) && $polishedPhotos->isNotEmpty())
                        <div id="polished-photos" class="mt-7 rounded-2xl border border-amber-200/80 bg-amber-50/50 p-5 sm:p-6">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-sm font-semibold text-stone-900">Polished Product Photos</h3>
                                    <p class="mt-0.5 text-xs text-stone-600">Please review the finished polish &amp; design and confirm on WhatsApp.</p>
                                </div>
                                <a
                                    href="{{ $confirmOnWhatsappUrl }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center justify-center rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white transition hover:bg-emerald-700"
                                >
                                    Confirm Design &amp; Finish on WhatsApp
                                </a>
                            </div>

                            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                                @foreach ($polishedPhotos as $pIdx => $photo)
                                    @php
                                        $imgUrl = route('tracking.polished-photo', ['attachment' => $photo->id, 't' => $order->tracking_token]);
                                        $thumbUrl = route('tracking.polished-photo', ['attachment' => $photo->id, 't' => $order->tracking_token, 'thumb' => 1]);
                                    @endphp
                                    <a
                                        href="{{ $imgUrl }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="group overflow-hidden rounded-xl border border-stone-200 bg-white shadow-sm transition hover:border-amber-400"
                                    >
                                        <img src="{{ $thumbUrl }}" alt="Polished photo {{ $pIdx + 1 }}" width="240" height="144" loading="lazy" class="h-36 w-full object-cover transition group-hover:scale-105">
                                        <div class="px-2.5 py-1.5 text-[11px] font-medium text-stone-700">Polished Finish #{{ $pIdx + 1 }}</div>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Private Financial Card --}}
                    <div class="mt-7 rounded-2xl border border-stone-200/80 bg-stone-50/70 p-5 sm:p-6">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-stone-900">Payment &amp; Billing Summary</h3>
                            @php
                                $payBadge = match ($order->payment_status) {
                                    \App\Enums\PaymentStatus::AllPaid => 'border-emerald-200 bg-emerald-50 text-emerald-800',
                                    \App\Enums\PaymentStatus::PartialPaid => 'border-amber-200 bg-amber-50 text-amber-900',
                                    \App\Enums\PaymentStatus::Forfeited => 'border-red-200 bg-red-50 text-red-800',
                                    default => 'border-stone-200 bg-white text-stone-700',
                                };
                            @endphp
                            <span class="rounded-full border px-3 py-1 text-xs font-semibold {{ $payBadge }}">
                                {{ strtoupper($order->payment_status->label()) }}
                            </span>
                        </div>

                        <dl class="mt-5 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                            <div>
                                <dt class="text-xs text-stone-500">Grand Total</dt>
                                <dd class="mt-0.5 font-semibold tabular-nums text-stone-900">BDT {{ number_format((float) $order->grand_total, 2) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-stone-500">Advance Paid</dt>
                                <dd class="mt-0.5 font-medium tabular-nums text-stone-800">BDT {{ number_format((float) $order->advance_paid, 2) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-stone-500">Due Paid</dt>
                                <dd class="mt-0.5 font-medium tabular-nums text-stone-800">
                                    BDT {{ number_format((float) $duePaid, 2) }}
                                    @if ($dueTransactions->isNotEmpty())
                                        <span class="block text-xs font-normal text-stone-500">
                                            ({{ $dueTransactions->map(fn ($tx) => $tx->payment_method->label())->unique()->implode(', ') }})
                                        </span>
                                    @endif
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-stone-500">Remaining Due</dt>
                                <dd class="mt-0.5 font-semibold tabular-nums text-amber-900">BDT {{ number_format((float) $order->due_amount, 2) }}</dd>
                            </div>
                        </dl>

                        <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                            @if ($latestInvoice)
                                <a
                                    href="{{ route('tracking.invoice', ['t' => $order->tracking_token]) }}"
                                    class="inline-flex w-full sm:w-auto items-center justify-center rounded-xl bg-stone-900 px-4 py-3 sm:py-2.5 text-sm font-medium text-white transition hover:bg-stone-800"
                                >
                                    Download Invoice (PDF)
                                </a>
                            @endif

                            <a
                                href="{{ $whatsappChatUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex w-full sm:w-auto items-center justify-center rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 sm:py-2.5 text-sm font-medium text-emerald-900 transition hover:bg-emerald-100"
                            >
                                Chat with Showroom on WhatsApp
                            </a>
                        </div>
                    </div>
                </div>
            </section>
        @endif
    </main>
</body>
</html>
