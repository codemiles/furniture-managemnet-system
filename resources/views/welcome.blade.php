<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#d97706">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/logo.jpg') }}">
    <title>{{ config('erp.company_name') }} — Furniture ERP</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700&display=swap" rel="stylesheet" />
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        body {
            font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, sans-serif;
            background: radial-gradient(circle at 50% 0%, rgba(217, 119, 6, 0.08), transparent 55%), #f7f6f3;
        }
    </style>
</head>
<body class="flex min-h-screen flex-col justify-between text-stone-800 antialiased">
    <main class="flex flex-1 items-center justify-center px-4 py-10">
        <div class="w-full max-w-md rounded-2xl border border-stone-200/80 bg-white p-7 sm:p-10 text-center shadow-sm">
            @if (file_exists(public_path('images/logo.jpg')))
                <img src="{{ asset('images/logo.jpg') }}" alt="{{ config('erp.company_name') }}" width="64" height="64" class="mx-auto h-16 w-16 rounded-2xl border border-stone-200 object-cover shadow-xs">
            @endif

            <div class="mt-4 inline-flex items-center rounded-full border border-amber-200 bg-amber-50/80 px-3 py-1 text-[11px] font-semibold tracking-wide text-amber-800 uppercase">
                Order &amp; Production Portal
            </div>

            <h1 class="mt-3 text-xl font-bold tracking-tight text-stone-900">
                {{ config('erp.company_name') }}
            </h1>
            <p class="mt-1 text-sm text-stone-500">
                {{ config('erp.company_tagline') }}
            </p>

            <div class="mt-7 space-y-3">
                <a href="{{ route('tracking.index') }}"
                   class="flex min-h-[46px] w-full items-center justify-center rounded-xl bg-stone-900 px-5 py-3 text-sm font-semibold text-white transition hover:bg-stone-800">
                    Track Your Order
                </a>
                <a href="{{ url('/erp') }}"
                   class="flex min-h-[46px] w-full items-center justify-center rounded-xl border border-stone-200 bg-white px-5 py-3 text-sm font-semibold text-stone-700 transition hover:bg-stone-50">
                    Staff ERP Portal
                </a>
            </div>
        </div>
    </main>

    <footer class="py-6 text-center text-xs text-stone-400">
        {{ config('erp.company_name') }} &middot; Order Management &amp; Tracking
    </footer>
</body>
</html>
