<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Track Your Order — {{ config('company.name', config('erp.company_name')) }}</title>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        html, body {
            display: block;
            width: 100%;
            min-height: 100vh;
            margin: 0;
            opacity: 1;
            visibility: visible;
        }
        body {
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", "Nirmala UI", "Noto Sans Bengali", "Bangla Sangam MN", "Kohinoor Bangla", "Vrinda", Roboto, sans-serif;
            font-size: 14px;
            line-height: 1.5;
            background-color: #fafaf9;
            color: #1f2937;
        }
        @keyframes trkSpin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        .trk-spin {
            animation: trkSpin 0.8s linear infinite;
        }
        .trk-step-line {
            position: absolute;
            left: 15px;
            top: 32px;
            bottom: -14px;
            width: 2px;
            background-color: #e7e5e4;
        }
        .trk-step-line--done {
            background-color: #10b981;
        }
    </style>
</head>
<body class="min-h-screen bg-stone-50 text-stone-900 antialiased">
    @php
        $companyName = config('company.name', config('erp.company_name', 'RAHIMA ENTERPRISE'));
        $logoPath = file_exists(public_path('images/logo-icon.png'))
            ? asset('images/logo-icon.png')
            : (file_exists(public_path('images/logo.jpg')) ? asset('images/logo.jpg') : null);
        $hasResults = isset($results) && is_array($results) && count($results) > 0;
        $isPhoneQuery = preg_match('/^01[0-9]{9}$/', $query ?? '') === 1;
        // Keep input filled when not found; never echo back a matched customer phone on Tier 1 results.
        $inputValue = ($hasResults && $isPhoneQuery) ? '' : ($query ?? '');
        $stepsList = [
            1 => 'Production Processing',
            2 => 'Polish Processing',
            3 => 'Ready to Delivery',
            4 => 'Delivered',
        ];
    @endphp

    <header class="border-b border-stone-200 bg-white/95 backdrop-blur">
        <div class="mx-auto flex max-w-3xl items-center justify-between gap-3 px-4 py-3.5 sm:py-4">
            <a href="{{ url('/track-order') }}" class="flex min-w-0 items-center gap-3">
                @if ($logoPath)
                    <img src="{{ $logoPath }}" alt="{{ $companyName }}" width="40" height="40" class="h-10 w-10 shrink-0 rounded-lg border border-stone-200 bg-white object-contain p-0.5">
                @endif
                <div class="min-w-0">
                    <div class="truncate text-sm sm:text-base font-bold tracking-tight text-stone-900">{{ $companyName }}</div>
                    <div class="text-xs text-[#4B5563]">Order Status Tracker</div>
                </div>
            </a>
            <a href="{{ url('/track-order') }}" class="inline-flex shrink-0 items-center justify-center rounded-lg border border-stone-300 bg-white px-3.5 py-2 text-xs sm:text-sm font-medium text-stone-800 transition hover:border-stone-400 hover:bg-stone-50">
                New Search
            </a>
        </div>
    </header>

    <main class="mx-auto max-w-3xl px-4 py-6 sm:py-10">
        {{-- Search Box --}}
        <section class="rounded-2xl border border-stone-200 bg-white p-5 sm:p-8 shadow-sm">
            <h1 class="text-lg sm:text-xl font-semibold tracking-tight text-stone-900">Track Your Furniture Order</h1>
            <p class="mt-1.5 text-sm text-[#4B5563]">
                Enter your <span class="font-medium text-stone-800">Customer ID</span> (CUST-XXXX),
                <span class="font-medium text-stone-800">Invoice No</span> (INV-XXXX), or
                <span class="font-medium text-stone-800">Phone</span> (01XXXXXXXXX).
            </p>

            <form id="trk-search-form" method="GET" action="{{ route('tracking.index') }}" class="mt-5 flex flex-col gap-3 sm:flex-row">
                <input
                    type="text"
                    name="q"
                    value="{{ $inputValue }}"
                    placeholder="CUST-0001, INV-0001, or 01XXXXXXXXX"
                    required
                    autocomplete="off"
                    class="w-full rounded-xl border border-stone-300 bg-stone-50/50 px-4 py-3 text-base sm:py-2.5 sm:text-sm text-stone-900 placeholder-[#6B7280] focus:border-stone-500 focus:bg-white focus:outline-none"
                >
                <button
                    id="trk-submit-btn"
                    type="submit"
                    class="inline-flex w-full sm:w-auto shrink-0 cursor-pointer items-center justify-center gap-2 rounded-xl bg-stone-900 px-6 py-3 sm:py-2.5 text-sm font-medium text-white transition hover:bg-stone-800 disabled:cursor-not-allowed disabled:opacity-75"
                >
                    <svg id="trk-submit-spinner" class="trk-spin hidden h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                    </svg>
                    <span id="trk-submit-label">Check Status</span>
                </button>
            </form>
        </section>

        @if ($mode === 'rate_limited')
            <div class="mt-6 rounded-2xl border border-red-200 bg-red-50 p-5 text-sm text-red-900">
                <span class="font-semibold">Too many tries.</span> Please wait a minute and try again.
            </div>
        @elseif ($mode === 'invalid_token')
            <div class="mt-6 rounded-2xl border border-red-200 bg-red-50 p-5 text-sm text-red-900">
                <span class="font-semibold">Invalid tracking link.</span> Please verify the QR code on your invoice or use the search box above.
            </div>
        @elseif ($mode === 'tier1')
            <section class="mt-6 space-y-4">
                @if (count($results) === 0)
                    <div class="rounded-2xl border border-stone-200 bg-white p-7 sm:p-8 text-center text-sm text-[#4B5563]">
                        We couldn't find an order with this ID or number. Please check and try again.
                    </div>
                @else
                    @php $isMulti = count($results) > 1; @endphp

                    @if ($isMulti)
                        {{-- Compact Multi-Order Picker --}}
                        <div class="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 shadow-sm">
                            <div class="text-xs font-semibold uppercase tracking-wider text-[#4B5563]">
                                {{ count($results) }} orders found &middot; Tap an order to view details
                            </div>
                            <div class="mt-3 divide-y divide-stone-100">
                                @foreach ($results as $rIdx => $item)
                                    @php
                                        $firstItem = $item['items'][0] ?? null;
                                        $extraCount = max(0, count($item['items']) - 1);
                                        $modelSummary = $firstItem
                                            ? $firstItem['model_name'].($extraCount > 0 ? " (+{$extraCount} more)" : '')
                                            : 'Furniture Order';
                                    @endphp
                                    <button
                                        type="button"
                                        data-trk-pick="{{ $rIdx }}"
                                        aria-expanded="{{ $rIdx === 0 ? 'true' : 'false' }}"
                                        class="trk-pick-btn flex w-full items-center justify-between gap-3 rounded-xl px-3 py-3.5 text-left transition hover:bg-stone-50 {{ $rIdx === 0 ? 'bg-stone-100/80 ring-1 ring-stone-300' : '' }}"
                                    >
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="text-sm font-semibold text-stone-900">{{ $item['invoice_no'] }}</span>
                                                <span class="rounded-full border border-stone-200 bg-white px-2.5 py-0.5 text-xs font-medium text-stone-800">{{ $item['public_status'] }}</span>
                                            </div>
                                            <div class="mt-1 truncate text-sm text-stone-800">{{ $modelSummary }}</div>
                                            <div class="mt-0.5 text-xs text-[#4B5563]">
                                                {{ $item['status_line'] }} &middot; {{ $item['delivery_label'] }}: <span class="font-medium text-stone-800">{{ $item['expected_delivery_date'] }}</span>@if (!empty($item['delivery_hint'])) ({{ $item['delivery_hint'] }})@endif
                                            </div>
                                        </div>
                                        <svg class="h-5 w-5 shrink-0 text-[#4B5563]" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @foreach ($results as $rIdx => $item)
                        @php
                            $currentStep = (int) $item['public_step_index'];
                            $isDelivered = (bool) ($item['is_delivered'] ?? false);
                            $statusPillClass = match (true) {
                                $item['is_cancelled'] => 'border-red-200 bg-red-50 text-red-800',
                                $item['is_servicing'] => 'border-amber-200 bg-amber-50 text-amber-900',
                                $isDelivered => 'border-emerald-200 bg-emerald-50 text-emerald-800',
                                default => 'border-stone-200 bg-stone-100 text-stone-800',
                            };
                        @endphp
                        <div
                            data-trk-detail="{{ $rIdx }}"
                            class="rounded-2xl border border-stone-200 bg-white p-5 sm:p-8 shadow-sm {{ ($isMulti && $rIdx > 0) ? 'hidden' : '' }}"
                        >
                            {{-- Status Headline + Delivery Date --}}
                            <div class="border-b border-stone-100 pb-5">
                                <div class="flex flex-wrap items-start justify-between gap-2.5">
                                    <div>
                                        <div class="text-xs font-medium uppercase tracking-wider text-[#4B5563]">
                                            {{ $item['invoice_no'] }} &middot; {{ $item['customer_code'] }}
                                        </div>
                                        <h2 class="mt-1 text-lg sm:text-xl font-semibold tracking-tight text-stone-900">
                                            {{ $item['status_line'] }}
                                        </h2>
                                    </div>
                                    <span class="inline-flex shrink-0 items-center rounded-full border px-3 py-1 text-xs font-semibold {{ $statusPillClass }}">
                                        {{ $item['public_status'] }}
                                    </span>
                                </div>

                                <div class="mt-3 text-sm sm:text-base text-[#4B5563]">
                                    {{ $item['delivery_label'] }}:
                                    <span class="font-semibold text-stone-900">{{ $item['expected_delivery_date'] }}</span>
                                    @if (! empty($item['delivery_hint']))
                                        <span class="text-sm font-medium {{ $item['delivery_hint'] === 'today' ? 'text-emerald-700' : 'text-[#4B5563]' }}">({{ $item['delivery_hint'] }})</span>
                                    @endif
                                </div>
                            </div>

                            {{-- 4-Stage Customer Stepper --}}
                            @if ($item['is_cancelled'])
                                <div class="mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-900">
                                    Status: Order Cancelled
                                </div>
                            @elseif ($item['is_servicing'])
                                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">
                                    Status: Servicing In Progress
                                </div>
                            @else
                                {{-- Phone (< 640px): Vertical timeline with connecting line --}}
                                <ol class="mt-5 flex flex-col gap-3.5 sm:hidden">
                                    @foreach ($stepsList as $idx => $label)
                                        @php
                                            $completed = $idx < $currentStep || ($currentStep === 4 && $isDelivered);
                                            $isCurrent = $idx === $currentStep && ! $isDelivered;
                                        @endphp
                                        <li class="relative flex items-center gap-3.5">
                                            @if ($idx < 4)
                                                <span class="trk-step-line {{ $completed ? 'trk-step-line--done' : '' }}" aria-hidden="true"></span>
                                            @endif
                                            <span class="relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $completed ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-stone-900 text-white ring-4 ring-stone-200' : 'border border-stone-300 bg-stone-100 text-[#4B5563]') }}">
                                                @if ($completed)
                                                    <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                        <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" />
                                                    </svg>
                                                @else
                                                    {{ $idx }}
                                                @endif
                                            </span>
                                            <div class="flex-1 rounded-xl border px-3.5 py-2.5 {{ $completed ? 'border-emerald-200 bg-emerald-50/80 text-emerald-950' : ($isCurrent ? 'border-stone-900 bg-stone-50 text-stone-900' : 'border-stone-200 bg-white text-[#4B5563]') }}">
                                                <div class="flex items-center justify-between gap-2">
                                                    <span class="text-sm {{ ($completed || $isCurrent) ? 'font-semibold' : 'font-medium' }}">{{ $label }}</span>
                                                    @if ($isCurrent)
                                                        <span class="rounded-full bg-stone-900 px-2 py-0.5 text-xs font-medium text-white">Now</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>

                                {{-- Tablet/Desktop (>= 640px): 4-column horizontal row --}}
                                <div class="mt-5 hidden sm:grid sm:grid-cols-4 sm:gap-2.5">
                                    @foreach ($stepsList as $idx => $label)
                                        @php
                                            $completed = $idx < $currentStep || ($currentStep === 4 && $isDelivered);
                                            $isCurrent = $idx === $currentStep && ! $isDelivered;
                                        @endphp
                                        <div class="rounded-xl border p-3.5 text-center transition {{ $completed ? 'border-emerald-200 bg-emerald-50 text-emerald-950' : ($isCurrent ? 'border-stone-900 bg-stone-50 text-stone-900 ring-1 ring-stone-900/10' : 'border-stone-200 bg-stone-50/50 text-[#4B5563]') }}">
                                            <div class="mx-auto flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold {{ $completed ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-stone-900 text-white' : 'border border-stone-300 bg-white text-[#4B5563]') }}">
                                                @if ($completed)
                                                    <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                        <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" />
                                                    </svg>
                                                @else
                                                    {{ $idx }}
                                                @endif
                                            </div>
                                            <div class="mt-2 text-xs leading-snug {{ ($completed || $isCurrent) ? 'font-semibold' : 'font-medium' }}">{{ $label }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            {{-- Ordered Models --}}
                            <div class="mt-6">
                                <div class="text-xs font-semibold uppercase tracking-wider text-[#4B5563]">Ordered Models</div>
                                <ul class="mt-2 divide-y divide-stone-100 text-sm">
                                    @foreach ($item['items'] as $line)
                                        <li class="flex flex-wrap items-center justify-between gap-2 py-2.5">
                                            <div>
                                                <span class="font-medium text-stone-900">{{ $line['model_name'] }}</span>
                                                @if (! empty($line['model_code']))
                                                    <span class="text-xs text-[#4B5563]">&middot; {{ $line['model_code'] }}</span>
                                                @endif
                                            </div>
                                            <span class="text-sm font-medium text-[#4B5563]">Qty {{ $line['quantity'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>

                            {{-- Contact Row --}}
                            <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-stone-100 pt-4">
                                <span class="text-sm font-medium text-[#4B5563]">Questions about your order?</span>
                                <div class="flex flex-wrap items-center gap-2">
                                    @if (! empty($companyCallTel))
                                        <a
                                            href="{{ $companyCallTel }}"
                                            class="inline-flex items-center gap-1.5 rounded-lg border border-stone-300 bg-white px-3.5 py-2 text-xs sm:text-sm font-medium text-stone-800 transition hover:bg-stone-50"
                                        >
                                            <svg class="h-4 w-4 text-stone-700" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                <path fill-rule="evenodd" d="M2 3.5A1.5 1.5 0 013.5 2h1.148a1.5 1.5 0 011.465 1.175l.716 3.223a1.5 1.5 0 01-1.052 1.767l-.933.267c-.41.117-.643.555-.48.95a11.542 11.542 0 006.254 6.254c.395.163.833-.07.95-.48l.267-.933a1.5 1.5 0 011.767-1.052l3.223.716A1.5 1.5 0 0118 15.352V16.5a1.5 1.5 0 01-1.5 1.5H15c-1.149 0-2.263-.15-3.326-.43A13.022 13.022 0 012.43 8.326 13.019 13.019 0 012 5V3.5z" clip-rule="evenodd" />
                                            </svg>
                                            Call
                                        </a>
                                    @endif
                                    <a
                                        href="{{ $item['whatsapp_url'] }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs sm:text-sm font-medium text-emerald-900 transition hover:bg-emerald-100"
                                    >
                                        <svg class="h-4 w-4 text-emerald-700" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path fill-rule="evenodd" d="M10 2c-4.418 0-8 3.23-8 7.214 0 1.41.454 2.725 1.24 3.836L2 17.5l4.66-1.224A8.48 8.48 0 0010 16.428c4.418 0 8-3.23 8-7.214C18 5.23 14.418 2 10 2zm-2.5 6.25a.75.75 0 000 1.5h5a.75.75 0 000-1.5h-5zm0 2.5a.75.75 0 000 1.5h3.5a.75.75 0 000-1.5H7.5z" clip-rule="evenodd" />
                                        </svg>
                                        WhatsApp
                                    </a>
                                </div>
                            </div>

                            <p class="mt-4 text-xs text-[#4B5563]">
                                Private billing details and invoice download are only visible via the QR code or WhatsApp link sent to you.
                            </p>
                        </div>
                    @endforeach
                @endif
            </section>
        @elseif ($mode === 'tier2' && isset($order))
            @php
                $tier2Location = $order->delivery_location ?: $order->customer->district;
                $isDelivered2 = $order->internal_status === \App\Enums\OrderStatus::Delivered;
                $isCancelled2 = $order->internal_status === \App\Enums\OrderStatus::Cancelled;
                $isServicing2 = $order->internal_status === \App\Enums\OrderStatus::ServicingRequired;
                $currentStep2 = $order->internal_status->publicStepIndex();
                $statusPillClass2 = match (true) {
                    $isCancelled2 => 'border-red-200 bg-red-50 text-red-800',
                    $isServicing2 => 'border-amber-200 bg-amber-50 text-amber-900',
                    $isDelivered2 => 'border-emerald-200 bg-emerald-50 text-emerald-800',
                    default => 'border-stone-200 bg-stone-100 text-stone-800',
                };
            @endphp
            <section class="mt-6 space-y-5">
                <div class="rounded-2xl border border-stone-200 bg-white p-5 sm:p-8 shadow-sm">
                    {{-- Header + Status Line + Delivery Date --}}
                    <div class="border-b border-stone-100 pb-5">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-[#4B5563]">
                                    Private Order Summary &middot; {{ $order->invoice_no }} &middot; {{ $order->customer->customer_code }}
                                </div>
                                <h2 class="mt-1 text-lg sm:text-xl font-semibold tracking-tight text-stone-900">
                                    {{ $statusLine }}
                                </h2>
                                <div class="mt-1 text-sm text-[#4B5563]">
                                    <span class="font-medium text-stone-800">{{ $order->customer->full_name }}</span>@if ($tier2Location) &mdash; {{ $tier2Location }}@endif
                                </div>
                            </div>
                            <span class="inline-flex shrink-0 items-center rounded-full border px-3 py-1 text-xs font-semibold {{ $statusPillClass2 }}">
                                {{ $order->internal_status->publicLabel() }}
                            </span>
                        </div>

                        <div class="mt-3 text-sm sm:text-base text-[#4B5563]">
                            {{ $deliveryInfo['label'] }}:
                            <span class="font-semibold text-stone-900">{{ $deliveryInfo['date'] }}</span>
                            @if (! empty($deliveryInfo['hint']))
                                <span class="text-sm font-medium {{ $deliveryInfo['hint'] === 'today' ? 'text-emerald-700' : 'text-[#4B5563]' }}">({{ $deliveryInfo['hint'] }})</span>
                            @endif
                        </div>
                    </div>

                    {{-- 4-Stage Stepper --}}
                    @if ($isCancelled2)
                        <div class="mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-900">
                            Status: Order Cancelled
                        </div>
                    @elseif ($isServicing2)
                        <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">
                            Status: Servicing In Progress
                        </div>
                    @else
                        {{-- Phone (< 640px): Vertical timeline with connecting line --}}
                        <ol class="mt-5 flex flex-col gap-3.5 sm:hidden">
                            @foreach ($stepsList as $idx => $label)
                                @php
                                    $completed = $idx < $currentStep2 || ($currentStep2 === 4 && $isDelivered2);
                                    $isCurrent = $idx === $currentStep2 && ! $isDelivered2;
                                @endphp
                                <li class="relative flex items-center gap-3.5">
                                    @if ($idx < 4)
                                        <span class="trk-step-line {{ $completed ? 'trk-step-line--done' : '' }}" aria-hidden="true"></span>
                                    @endif
                                    <span class="relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $completed ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-stone-900 text-white ring-4 ring-stone-200' : 'border border-stone-300 bg-stone-100 text-[#4B5563]') }}">
                                        @if ($completed)
                                            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" />
                                            </svg>
                                        @else
                                            {{ $idx }}
                                        @endif
                                    </span>
                                    <div class="flex-1 rounded-xl border px-3.5 py-2.5 {{ $completed ? 'border-emerald-200 bg-emerald-50/80 text-emerald-950' : ($isCurrent ? 'border-stone-900 bg-stone-50 text-stone-900' : 'border-stone-200 bg-white text-[#4B5563]') }}">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-sm {{ ($completed || $isCurrent) ? 'font-semibold' : 'font-medium' }}">{{ $label }}</span>
                                            @if ($isCurrent)
                                                <span class="rounded-full bg-stone-900 px-2 py-0.5 text-xs font-medium text-white">Now</span>
                                            @endif
                                        </div>
                                    </div>
                                </li>
                            @endforeach
                        </ol>

                        {{-- Tablet/Desktop (>= 640px): 4-column horizontal row --}}
                        <div class="mt-5 hidden sm:grid sm:grid-cols-4 sm:gap-2.5">
                            @foreach ($stepsList as $idx => $label)
                                @php
                                    $completed = $idx < $currentStep2 || ($currentStep2 === 4 && $isDelivered2);
                                    $isCurrent = $idx === $currentStep2 && ! $isDelivered2;
                                @endphp
                                <div class="rounded-xl border p-3.5 text-center transition {{ $completed ? 'border-emerald-200 bg-emerald-50 text-emerald-950' : ($isCurrent ? 'border-stone-900 bg-stone-50 text-stone-900 ring-1 ring-stone-900/10' : 'border-stone-200 bg-stone-50/50 text-[#4B5563]') }}">
                                    <div class="mx-auto flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold {{ $completed ? 'bg-emerald-600 text-white' : ($isCurrent ? 'bg-stone-900 text-white' : 'border border-stone-300 bg-white text-[#4B5563]') }}">
                                        @if ($completed)
                                            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" />
                                            </svg>
                                        @else
                                            {{ $idx }}
                                        @endif
                                    </div>
                                    <div class="mt-2 text-xs leading-snug {{ ($completed || $isCurrent) ? 'font-semibold' : 'font-medium' }}">{{ $label }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Item Details --}}
                    <div class="mt-7">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-[#4B5563]">Item Details</h3>
                        <div class="mt-2.5 overflow-x-auto">
                            <table class="w-full border-collapse text-left text-sm">
                                <thead>
                                    <tr class="border-b border-stone-200 text-xs font-semibold text-[#4B5563]">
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
                                                @if ($item->model_code_snapshot)
                                                    <div class="text-xs text-[#4B5563]">{{ $item->model_code_snapshot }}</div>
                                                @endif
                                            </td>
                                            <td class="py-3 pr-3 text-xs sm:text-sm text-[#4B5563]">
                                                {{ $item->wood_type ?: 'Standard' }} / {{ $item->polish_color ?: 'Standard' }}
                                                @if ($item->displaySize())
                                                    <div class="mt-0.5 text-xs text-[#4B5563]">Size: {{ $item->displaySize() }}</div>
                                                @endif
                                                @if ($item->custom_notes)
                                                    <div class="mt-0.5 text-xs text-[#4B5563]">{{ $item->custom_notes }}</div>
                                                @endif
                                            </td>
                                            <td class="py-3 pr-3 text-right tabular-nums text-stone-800">{{ $item->quantity }}</td>
                                            <td class="py-3 text-right font-medium tabular-nums text-stone-900">BDT {{ number_format((float) $item->line_total, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- Polished Product Confirmation Photos (if shared) --}}
                    @if (isset($polishedPhotos) && $polishedPhotos->isNotEmpty())
                        <div id="polished-photos" class="mt-7 rounded-2xl border border-amber-200 bg-amber-50/60 p-5 sm:p-6">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-sm font-semibold text-stone-900">Polished Product Photos</h3>
                                    <p class="mt-0.5 text-xs sm:text-sm text-[#4B5563]">Please review the finished polish &amp; design and confirm on WhatsApp.</p>
                                </div>
                                <a
                                    href="{{ $confirmOnWhatsappUrl }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center justify-center rounded-xl bg-emerald-600 px-3.5 py-2 text-xs sm:text-sm font-semibold text-white transition hover:bg-emerald-700"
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
                                        <div class="px-2.5 py-1.5 text-xs font-medium text-stone-800">Polished Finish #{{ $pIdx + 1 }}</div>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Private Financial Card --}}
                    <div class="mt-7 rounded-2xl border border-stone-200 bg-stone-50/80 p-5 sm:p-6">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-stone-900">Payment &amp; Billing Summary</h3>
                            @php
                                $payBadge = match ($order->payment_status) {
                                    \App\Enums\PaymentStatus::AllPaid => 'border-emerald-200 bg-emerald-50 text-emerald-800',
                                    \App\Enums\PaymentStatus::PartialPaid => 'border-amber-200 bg-amber-50 text-amber-900',
                                    \App\Enums\PaymentStatus::Forfeited => 'border-red-200 bg-red-50 text-red-800',
                                    default => 'border-stone-200 bg-white text-stone-800',
                                };
                            @endphp
                            <span class="rounded-full border px-3 py-1 text-xs font-semibold {{ $payBadge }}">
                                {{ strtoupper($order->payment_status->label()) }}
                            </span>
                        </div>

                        <dl class="mt-5 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                            <div>
                                <dt class="text-xs font-medium text-[#4B5563]">Grand Total</dt>
                                <dd class="mt-0.5 font-semibold tabular-nums text-stone-900">BDT {{ number_format((float) $order->grand_total, 2) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-[#4B5563]">Advance Paid</dt>
                                <dd class="mt-0.5 font-medium tabular-nums text-stone-800">BDT {{ number_format((float) $order->advance_paid, 2) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-[#4B5563]">Due Paid</dt>
                                <dd class="mt-0.5 font-medium tabular-nums text-stone-800">
                                    BDT {{ number_format((float) $duePaid, 2) }}
                                    @if ($dueTransactions->isNotEmpty())
                                        <span class="block text-xs font-normal text-[#4B5563]">
                                            ({{ $dueTransactions->map(fn ($tx) => $tx->payment_method->label())->unique()->implode(', ') }})
                                        </span>
                                    @endif
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-[#4B5563]">Remaining Due</dt>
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

                    {{-- Contact Row --}}
                    <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-stone-100 pt-4">
                        <span class="text-sm font-medium text-[#4B5563]">Questions about your order?</span>
                        <div class="flex flex-wrap items-center gap-2">
                            @if (! empty($companyCallTel))
                                <a
                                    href="{{ $companyCallTel }}"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-stone-300 bg-white px-3.5 py-2 text-xs sm:text-sm font-medium text-stone-800 transition hover:bg-stone-50"
                                >
                                    <svg class="h-4 w-4 text-stone-700" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M2 3.5A1.5 1.5 0 013.5 2h1.148a1.5 1.5 0 011.465 1.175l.716 3.223a1.5 1.5 0 01-1.052 1.767l-.933.267c-.41.117-.643.555-.48.95a11.542 11.542 0 006.254 6.254c.395.163.833-.07.95-.48l.267-.933a1.5 1.5 0 011.767-1.052l3.223.716A1.5 1.5 0 0118 15.352V16.5a1.5 1.5 0 01-1.5 1.5H15c-1.149 0-2.263-.15-3.326-.43A13.022 13.022 0 012.43 8.326 13.019 13.019 0 012 5V3.5z" clip-rule="evenodd" />
                                    </svg>
                                    Call
                                </a>
                            @endif
                            <a
                                href="{{ $whatsappChatUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs sm:text-sm font-medium text-emerald-900 transition hover:bg-emerald-100"
                            >
                                <svg class="h-4 w-4 text-emerald-700" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M10 2c-4.418 0-8 3.23-8 7.214 0 1.41.454 2.725 1.24 3.836L2 17.5l4.66-1.224A8.48 8.48 0 0010 16.428c4.418 0 8-3.23 8-7.214C18 5.23 14.418 2 10 2zm-2.5 6.25a.75.75 0 000 1.5h5a.75.75 0 000-1.5h-5zm0 2.5a.75.75 0 000 1.5h3.5a.75.75 0 000-1.5H7.5z" clip-rule="evenodd" />
                                </svg>
                                WhatsApp
                            </a>
                        </div>
                    </div>
                </div>
            </section>
        @endif
    </main>

    <script>
        (function () {
            var form = document.getElementById('trk-search-form');
            var btn = document.getElementById('trk-submit-btn');
            var spinner = document.getElementById('trk-submit-spinner');
            var label = document.getElementById('trk-submit-label');

            if (form && btn) {
                form.addEventListener('submit', function () {
                    btn.disabled = true;
                    if (spinner) spinner.classList.remove('hidden');
                    if (label) label.textContent = 'Checking...';
                });

                window.addEventListener('pageshow', function () {
                    btn.disabled = false;
                    if (spinner) spinner.classList.add('hidden');
                    if (label) label.textContent = 'Check Status';
                });
            }

            var pickers = document.querySelectorAll('[data-trk-pick]');
            if (pickers.length > 0) {
                pickers.forEach(function (picker) {
                    picker.addEventListener('click', function () {
                        var target = picker.getAttribute('data-trk-pick');
                        document.querySelectorAll('[data-trk-detail]').forEach(function (card) {
                            if (card.getAttribute('data-trk-detail') === target) {
                                card.classList.remove('hidden');
                            } else {
                                card.classList.add('hidden');
                            }
                        });
                        pickers.forEach(function (p) {
                            var active = p.getAttribute('data-trk-pick') === target;
                            p.setAttribute('aria-expanded', active ? 'true' : 'false');
                            if (active) {
                                p.classList.add('bg-stone-100/80', 'ring-1', 'ring-stone-300');
                            } else {
                                p.classList.remove('bg-stone-100/80', 'ring-1', 'ring-stone-300');
                            }
                        });
                        var activeCard = document.querySelector('[data-trk-detail="' + target + '"]');
                        if (activeCard && typeof activeCard.scrollIntoView === 'function') {
                            activeCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                        }
                    });
                });
            }
        })();
    </script>
</body>
</html>
