{{-- Groups that have not moved into the editor yet: a read-only summary and a link to where they are edited today. --}}
<div class="flex flex-col gap-3" data-test="group-summary">
    <div class="flex gap-2.5 rounded-xl bg-[#eef4ff] px-4 py-3 text-sm leading-5 text-[#1849a9]" data-test="group-callout">
        <x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 size-4 shrink-0" />
        <p>This group moves into this page in the next step. Until then, edit it in the current editor. Your changes show here.</p>
    </div>
    @foreach ($problems as $reason)
        <p class="flex items-center gap-2 rounded-lg bg-[#fff7e6] px-3.5 py-2.5 text-sm text-[#a15c07]"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-4 shrink-0" />{{ $reason }}</p>
    @endforeach
    @foreach ($cards as $card)
        <div class="flex flex-col gap-1.5 rounded-xl border border-[#e4e7ec] bg-white px-5 py-4 shadow-sm" data-test="summary-card">
            <div class="flex items-center gap-2">
                <p class="flex-1 text-[15px] font-medium leading-5 text-[#0e1726]">{{ $card['label'] }}</p>
                <x-filament::badge color="primary" icon="heroicon-m-square-3-stack-3d" size="sm">On publish</x-filament::badge>
            </div>
            <p class="text-[13px] leading-[18px] text-[#475467]">{{ $card['summary'] }}</p>
            @foreach ($card['problems'] as $reason)
                <p class="text-[13px] leading-[18px] text-[#a15c07]">{{ $reason }}</p>
            @endforeach
        </div>
    @endforeach
    <div class="flex flex-wrap gap-2">
        @foreach ($links as $link)
            <x-filament::button tag="a" :href="$link['url']" color="gray" icon="heroicon-o-arrow-top-right-on-square">{{ $link['label'] }}</x-filament::button>
        @endforeach
    </div>
</div>
