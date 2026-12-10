@php($t = fn (mixed $value): Illuminate\Support\HtmlString => new Illuminate\Support\HtmlString((string) $value))
{{ $t($content->heading) }}

@foreach ($content->lines as $line)
{{ $t($line) }}

@endforeach
@foreach ($content->rows as [$label, $value])
{{ $t($label) }}: {{ $t($value) }}
@endforeach
@if ($content->actionUrl !== null)

{{ $t($content->actionLabel) }}: {{ $t($content->actionUrl) }}
@endif
@if ($content->footnote !== null)

{{ $t($content->footnote) }}
@endif

{{ $t($brand->name) }}@if ($brand->contractName !== null) - for {{ $t($brand->contractName) }}@endif
