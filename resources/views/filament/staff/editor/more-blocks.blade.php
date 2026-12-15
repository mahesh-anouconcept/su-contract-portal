{{-- "More blocks for this group", Figma B-07: blocks that are not built yet, with no setting behind them. --}}
<div class="flex flex-col gap-3" data-test="more-blocks">
    <p class="text-xs font-semibold uppercase tracking-wide text-[#667085]">{{ $title }}</p>
    @foreach ($blocks as [$name, $text, $badge])
        @include('filament.staff.editor.reserved', ['title' => $name, 'text' => $text, 'badge' => $badge])
    @endforeach
</div>
