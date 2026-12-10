{{-- The PDF of one invoice or credit note. All values are escaped; no user HTML, no images, no remote files. --}}
<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 20px; margin: 0 0 4px 0; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; border-bottom: 1px solid #333; padding: 4px 3px; }
        td { padding: 3px; border-bottom: 1px solid #ddd; vertical-align: top; }
        .right { text-align: right; }
        .muted { color: #555; }
        .block { margin-bottom: 14px; }
        .order td { background: #f3f3f3; font-weight: bold; }
        .totals td { border: 0; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="muted">{{ $number }}</p>

    <table class="block">
        <tr>
            <td style="border:0;width:50%">
                <strong>{{ $seller['legal_name'] }}</strong><br>
                ABN {{ $abnFormatted }}<br>
                {{ $seller['address'] }}<br>
                {{ $seller['email'] }}@if (! empty($seller['phone'])) &middot; {{ $seller['phone'] }}@endif
            </td>
            <td style="border:0;width:50%">
                <strong>To:</strong> {{ $buyer }}<br>
                @if ($recipient !== null) Attention: {{ $recipient }}<br>@endif
                Issue date: {{ $issuedOn }}<br>
                @if ($dueOn !== null) Due date: {{ $dueOn }}<br>@endif
                @if ($citesNumber !== null) Adjusts tax invoice {{ $citesNumber }}<br>@endif
            </td>
        </tr>
    </table>

    <table class="block">
        <thead>
            <tr><th>Description</th><th class="right">Quantity</th><th class="right">Price (incl. GST)</th><th class="right">Amount</th></tr>
        </thead>
        <tbody>
            @foreach ($orders as $orderId => $lines)
                <tr class="order"><td colspan="4">Order #{{ $orderId }}</td></tr>
                @foreach ($lines as $line)
                    <tr>
                        <td>{{ $line['description'] }}</td>
                        <td class="right">{{ $line['units'] }}</td>
                        <td class="right">{{ $line['unit'] }}</td>
                        <td class="right">{{ $line['total'] }}</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td class="right" style="width:80%">Total GST included in the amount</td><td class="right">{{ $gst }}</td></tr>
        <tr><td class="right"><strong>{{ $isCredit ? 'Total credited' : 'Total (incl. GST)' }}</strong></td><td class="right"><strong>{{ $total }}</strong></td></tr>
    </table>

    @if (! $isCredit && ! empty($seller['payment_details']))
        <p class="block"><strong>How to pay</strong><br>{{ $seller['payment_details'] }}</p>
    @endif
</body>
</html>
