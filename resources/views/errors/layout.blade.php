<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('code') — {{ config('erp.company_name', 'Rahima Enterprise') }}</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; }
    </style>
</head>
<body class="min-h-screen bg-stone-50 text-stone-800 antialiased flex items-center justify-center px-4">
    <div class="w-full max-w-md rounded-2xl border border-stone-200/80 bg-white p-8 text-center shadow-sm">
        <div class="inline-flex h-12 w-12 items-center justify-center rounded-xl border border-amber-200 bg-amber-50 text-sm font-bold text-amber-800">
            @yield('code')
        </div>
        <h1 class="mt-4 text-xl font-semibold tracking-tight text-stone-900">@yield('heading')</h1>
        <p class="mt-2 text-sm text-stone-500">@yield('message')</p>
        <div class="mt-6 flex flex-col gap-2.5 sm:flex-row sm:justify-center">
            <a href="{{ url('/erp') }}" class="inline-flex items-center justify-center rounded-xl bg-stone-900 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-stone-800">
                Go to ERP Dashboard
            </a>
            <a href="{{ url('/track-order') }}" class="inline-flex items-center justify-center rounded-xl border border-stone-200 bg-white px-5 py-2.5 text-sm font-medium text-stone-700 transition hover:bg-stone-50">
                Order Tracking
            </a>
        </div>
    </div>
</body>
</html>
