<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Unavailable — {{ config('company.name', 'RAHIMA ENTERPRISE') }}</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: #fafaf9; color: #1c1917; display: flex; min-height: 100vh; align-items: center; justify-content: center; padding: 20px; }
        .card { max-width: 420px; width: 100%; background: #fff; border: 1px solid #e7e5e4; border-radius: 16px; padding: 28px 24px; text-align: center; box-shadow: 0 8px 24px rgba(28,25,23,0.06); }
        .icon { width: 48px; height: 48px; margin: 0 auto 14px; border-radius: 12px; background: #fef3c7; color: #b45309; display: flex; align-items: center; justify-content: center; font-size: 22px; }
        h1 { margin: 0 0 8px; font-size: 1.15rem; font-weight: 700; }
        p { margin: 0 0 18px; font-size: 0.92rem; color: #57534e; line-height: 1.5; }
        a { display: inline-block; padding: 10px 18px; border-radius: 10px; background: #b45309; color: #fff; text-decoration: none; font-size: 0.88rem; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon" aria-hidden="true">!</div>
        <h1>This order is no longer available</h1>
        <p>The link you opened points to an order that has been removed. If you need help, please contact {{ config('company.name', 'RAHIMA ENTERPRISE') }}.</p>
        <a href="{{ route('tracking.index') }}">Track another order</a>
    </div>
</body>
</html>
