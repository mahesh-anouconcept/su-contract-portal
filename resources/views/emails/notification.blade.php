<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $content->heading }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f7;font-family:Arial,Helvetica,sans-serif;color:#222;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f7;padding:24px 0;">
    <tr><td align="center">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:6px;overflow:hidden;">
            <tr><td style="background:{{ $brand->colour }};padding:20px 24px;">
                <img src="{{ $brand->logoUrl }}" alt="{{ $brand->name }}" height="40" style="display:block;border:0;">
            </td></tr>
            <tr><td style="padding:24px;">
                <h1 style="margin:0 0 16px;font-size:20px;color:{{ $brand->colour }};">{{ $content->heading }}</h1>
                @foreach ($content->lines as $line)
                    <p style="margin:0 0 12px;font-size:15px;line-height:1.5;">{{ $line }}</p>
                @endforeach
                @if ($content->rows !== [])
                    <table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="margin:8px 0 16px;border-top:1px solid #e3e3e8;font-size:14px;">
                        @foreach ($content->rows as [$label, $value])
                            <tr style="border-bottom:1px solid #e3e3e8;">
                                <td style="border-bottom:1px solid #e3e3e8;">{{ $label }}</td>
                                <td align="right" style="border-bottom:1px solid #e3e3e8;">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endif
                @if ($content->actionUrl !== null)
                    <p style="margin:16px 0;">
                        <a href="{{ $content->actionUrl }}" style="display:inline-block;background:{{ $brand->colour }};color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:4px;font-size:15px;">{{ $content->actionLabel }}</a>
                    </p>
                @endif
                @if ($content->footnote !== null)
                    <p style="margin:12px 0 0;font-size:13px;color:#666;">{{ $content->footnote }}</p>
                @endif
            </td></tr>
            <tr><td style="padding:16px 24px;background:#f4f4f7;font-size:12px;color:#777;">
                {{ $brand->name }}@if ($brand->contractName !== null) &middot; for {{ $brand->contractName }}@endif
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
