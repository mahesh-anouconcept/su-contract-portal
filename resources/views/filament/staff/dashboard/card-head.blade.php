{{-- A dashboard card's heading row: title, optional caption, optional "see all" link (Figma card header). --}}
<div class="su-card-head">
    <div class="min-h-10 min-w-0 flex-1">
        <h2 class="su-h3">{{ $title }}</h2>
        @if (filled($caption ?? null))
            <p class="su-caption mt-0.5">{{ $caption }}</p>
        @endif
    </div>
    @if (filled($link ?? null))
        <a href="{{ $link }}" class="su-link">{{ $linkLabel }}<x-filament::icon icon="heroicon-m-arrow-right" /></a>
    @endif
</div>
