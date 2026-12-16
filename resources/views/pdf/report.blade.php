<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: Helvetica, DejaVu Sans, Arial, sans-serif; font-size: 10.5px; color: #1c1917; margin: 24px; }
        .header { border-bottom: 1.5px solid #292524; padding-bottom: 10px; margin-bottom: 14px; }
        .company { font-size: 15px; font-weight: bold; }
        .title { font-size: 13px; font-weight: bold; margin-top: 2px; color: #78350f; }
        .meta { font-size: 9.5px; color: #78716c; margin-top: 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #e7e5e4; padding: 6px 8px; text-align: left; }
        th { background: #fafaf9; font-weight: bold; font-size: 10px; color: #57534e; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company">{{ config('erp.company_name') }}</div>
        <div class="title">{{ $title }}</div>
        <div class="meta">Period (Asia/Dhaka): {{ $range['from_dhaka'] }} to {{ $range['to_dhaka'] }} | Generated: {{ $generatedAt }}</div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach ($headers as $h)
                    <th>{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($headers) }}">No records found for this period.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
