{{-- One staff-details list as a row, Figma B-06: its name, the first values as chips and Edit list. --}}
<div class="flex items-center gap-4 py-2.5" data-test="staff-list-{{ $list }}">
    <p class="w-32 shrink-0 text-sm font-medium text-[#0e1726]">{{ $label }}</p>
    <div class="flex min-w-0 flex-1 flex-wrap gap-2">
        @foreach (array_slice($values, 0, 4) as $value)
            <span class="rounded-full bg-[#eef0f3] px-2.5 py-0.5 text-xs font-medium text-[#344054]">{{ $value }}</span>
        @endforeach
        @if (count($values) > 4)
            <span class="rounded-full bg-[#eef0f3] px-2.5 py-0.5 text-xs font-medium text-[#344054]">+{{ count($values) - 4 }} more</span>
        @endif
        @if ($values === [])
            <span class="text-[13px] text-[#667085]">Nothing yet</span>
        @endif
    </div>
    <button type="button" x-on:click="open = ! open" class="flex items-center gap-1.5 text-sm font-medium text-[#0e1726]" data-test="edit-list-{{ $list }}"><x-filament::icon icon="heroicon-m-pencil-square" class="size-4" />Edit list</button>
</div>
