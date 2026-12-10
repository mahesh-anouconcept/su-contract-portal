{{ $content->heading }}

@foreach ($content->lines as $line)
{{ $line }}

@endforeach
@foreach ($content->rows as [$label, $value])
{{ $label }}: {{ $value }}
@endforeach
@if ($content->actionUrl !== null)

{{ $content->actionLabel }}: {{ $content->actionUrl }}
@endif
@if ($content->footnote !== null)

{{ $content->footnote }}
@endif

{{ $brand->name }}@if ($brand->contractName !== null) - for {{ $brand->contractName }}@endif
