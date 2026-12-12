<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <title>Packing slip, order #{{ $slip['order_id'] }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #101828; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .muted { color: #475467; }
        table { width: 100%; border-collapse: collapse; margin-top: 18px; }
        th { text-align: left; border-bottom: 2px solid #101828; padding: 6px 4px; }
        td { border-bottom: 1px solid #d0d5dd; padding: 8px 4px; }
        .qty { text-align: right; width: 60px; }
        .box { width: 12px; height: 12px; border: 1px solid #101828; display: inline-block; }
    </style>
</head>
<body>
    <h1>Packing slip</h1>
    <p class="muted">Order #{{ $slip['order_id'] }} · {{ $slip['contract'] }} · placed {{ $slip['placed_on'] }}</p>
    <table style="margin-top: 12px">
        <tr>
            <td style="border: 0; vertical-align: top; width: 50%"><strong>Ship to</strong><br>@foreach ($slip['ship_to'] as $part){{ $part }}<br>@endforeach</td>
            <td style="border: 0; vertical-align: top"><strong>For</strong><br>{{ $slip['person'] }}
                @foreach ($slip['fields'] as $field)<br><span class="muted">{{ $field['label'] }}:</span> {{ $field['value'] }}@endforeach
            </td>
        </tr>
    </table>
    <table>
        <thead><tr><th style="width: 24px"></th><th>Item</th><th class="qty">Qty</th></tr></thead>
        <tbody>
            @foreach ($slip['lines'] as $line)
                <tr><td><span class="box"></span></td><td>{{ $line['label'] }}</td><td class="qty">{{ $line['quantity'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
