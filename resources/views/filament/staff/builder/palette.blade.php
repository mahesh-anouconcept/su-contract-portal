{{-- Block palette, Figma 15:816: search, ready-made blocks (blue), your own fields (violet). Click adds the block to its part. --}}
<aside class="flex w-full flex-col gap-[18px] border-b border-[#e4e7ec] bg-[#fbfbfc] px-4 pb-6 pt-5 dark:border-white/10 dark:bg-gray-900 lg:w-[272px] lg:border-b-0 lg:border-r" x-data="{ q: '' }" data-test="builder-palette">
    <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Add to the contract</h2>
    <label class="flex h-[34px] items-center gap-2 rounded-lg border border-[#e4e7ec] bg-white px-2.5"><x-filament::icon icon="heroicon-m-magnifying-glass" class="size-4 text-[#667085]" /><input type="search" x-model="q" placeholder="Search blocks and fields" aria-label="Search blocks and fields" class="w-full border-0 bg-transparent p-0 text-[13px] leading-[18px] text-[#0e1726] placeholder:text-[#667085] focus:ring-0"></label>
    <div class="flex flex-col gap-2">
        <span class="text-[11px] font-semibold uppercase leading-4 tracking-[0.6px] text-[#667085]">Ready-made blocks</span>
        @foreach ($ready as $block)
            <button type="button" @if ($canEdit) wire:click="addBlock('{{ $block['part'] }}', '{{ $block['type'] }}')" @endif x-show="q === '' || @js(mb_strtolower($block['label'].' '.$block['description'])).includes(q.toLowerCase())" data-block="{{ $block['type'] }}"
                class="flex items-center gap-2.5 rounded-[10px] border border-[#e4e7ec] bg-white p-2.5 text-left hover:border-[#d0d5dd] dark:bg-gray-800">
                <span class="flex size-7 shrink-0 items-center justify-center rounded-[7px] bg-[#eef4ff] text-[#2451c2]"><x-filament::icon icon="heroicon-m-bolt" class="size-3.5" /></span>
                <span class="flex min-w-0 flex-1 flex-col gap-px"><span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $block['label'] }}</span><span class="text-xs font-medium leading-4 text-[#667085]">{{ $block['partLabel'] }}</span></span>
                <x-filament::icon icon="heroicon-m-plus" class="size-3.5 shrink-0 text-[#98a2b3]" />
            </button>
        @endforeach
    </div>
    <div class="flex flex-col gap-2">
        <span class="text-[11px] font-semibold uppercase leading-4 tracking-[0.6px] text-[#667085]">Your fields</span>
        @foreach ($custom as $block)
            <button type="button" @if ($canEdit) wire:click="addBlock('{{ $block['part'] }}', 'custom_fields')" @endif x-show="q === '' || @js(mb_strtolower($block['label'])).includes(q.toLowerCase())"
                class="flex items-center gap-2.5 rounded-[10px] border border-[#e4e7ec] bg-white p-2.5 text-left hover:border-[#d0d5dd] dark:bg-gray-800">
                <span class="flex size-7 shrink-0 items-center justify-center rounded-[7px] bg-[#f4f0ff] text-[#5b3cc4]"><x-filament::icon icon="heroicon-m-pencil" class="size-3.5" /></span>
                <span class="flex min-w-0 flex-1 flex-col gap-px"><span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $block['label'] }}</span><span class="text-xs font-medium leading-4 text-[#667085]">{{ $block['partLabel'] }}</span></span>
                <x-filament::icon icon="heroicon-m-plus" class="size-3.5 shrink-0 text-[#98a2b3]" />
            </button>
        @endforeach
    </div>
</aside>
