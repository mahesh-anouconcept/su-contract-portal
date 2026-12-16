{{-- A reserved "Coming later" card (spec 7b #15): space kept for later work, with no setting behind it. --}}
<div class="flex items-center gap-3 rounded-xl border border-dashed border-[#d0d5dd] bg-[#fafbfc] px-4 py-3" data-test="reserved-{{ \Illuminate\Support\Str::slug($title) }}">
    <x-filament::icon icon="heroicon-o-clock" class="size-5 shrink-0 text-[#667085]" />
    <div class="min-w-0 flex-1">
        <p class="text-sm font-medium leading-5 text-[#344054]">{{ $title }}</p>
        <p class="text-[13px] leading-[18px] text-[#667085]">{{ $text }}</p>
    </div>
    <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">{{ $badge ?? 'Coming later' }}</x-filament::badge>
</div>
