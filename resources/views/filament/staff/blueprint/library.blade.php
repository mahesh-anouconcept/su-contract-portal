{{-- Column 1: the block library. Drag a block into a part, or use "Add to this part" in the blueprint. --}}
@php($card = 'flex items-center gap-2.5 rounded-[11px] border border-[#e6e6ee] bg-white px-3 py-2.5 text-left hover:shadow-md dark:bg-gray-800')
<aside class="flex w-full flex-col gap-3 border-b border-[#e6e6ee] bg-white px-[18px] py-[18px] dark:bg-gray-900 lg:sticky lg:top-[60px] lg:h-[calc(100vh-60px)] lg:w-[290px] lg:self-start lg:overflow-y-auto lg:border-b-0 lg:border-r" x-data="{ q: '' }" data-test="blueprint-library">
    <div>
        <h2 class="flex items-center gap-1.5 text-[15px] font-semibold text-[#1d1d2b] dark:text-white">Block library
            <span class="inline-flex size-4 cursor-help items-center justify-center rounded-full border border-[#b9b9c9] text-[10px] font-bold text-[#6b6b80]" tabindex="0" role="img" aria-label="Drag a block into a part of the contract." x-tooltip="{ content: 'Drag a block into a part of the contract, or use “Add to this part” in the blueprint.', theme: $store.theme }">i</span>
        </h2>
    </div>
    <input type="search" x-model="q" placeholder="Search blocks" aria-label="Search blocks" class="w-full rounded-[10px] border border-[#e6e6ee] px-3 py-2 text-sm">
    @if ($canEdit)
        <button type="button" wire:click="addBlock('ordering', 'new')" class="w-full rounded-[10px] border-[1.5px] border-dashed border-[#b9b7e3] bg-[#efeefa] py-2.5 text-sm font-semibold text-[#242256] hover:bg-[#e4e2f8]" data-test="create-block">+ Create block</button>
    @endif
    <div class="flex flex-col gap-2">
        <span class="mt-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-[#6b6b80]">Ready-made</span>
        @foreach ($ready as $block)
            <div @if ($canEdit) draggable="true" x-on:dragstart="$event.dataTransfer.setData('text/plain', @js(json_encode(['source' => 'ready:'.$block['type'], 'part' => $block['part']])))" @endif
                x-show="q === '' || @js(mb_strtolower($block['label'].' '.$block['description'].' '.$block['partLabel'])).includes(q.toLowerCase())" data-block="{{ $block['type'] }}" class="{{ $card }}">
                <span class="flex size-[30px] shrink-0 items-center justify-center rounded-lg bg-[#efeefa] text-[#242256]"><x-filament::icon :icon="$block['icon']" class="size-4" /></span>
                <span class="flex min-w-0 flex-1 flex-col"><span class="text-[13px] font-semibold text-[#1d1d2b] dark:text-white">{{ $block['label'] }}</span><span class="truncate text-xs text-[#6b6b80]" title="{{ $block['description'] }}">{{ $block['partLabel'] }}</span></span>
            </div>
        @endforeach
    </div>
    <div class="flex flex-col gap-2">
        <span class="mt-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-[#6b6b80]">Your blocks</span>
        @forelse ($yours as $block)
            <div @if ($canEdit) draggable="true" x-on:dragstart="$event.dataTransfer.setData('text/plain', @js(json_encode(['source' => 'library:'.$block['id'], 'part' => null])))" @endif
                x-show="q === '' || @js(mb_strtolower($block['name'].' '.$block['fields'])).includes(q.toLowerCase())" data-library-block="{{ $block['id'] }}" class="{{ $card }}">
                <span class="flex size-[30px] shrink-0 items-center justify-center rounded-lg bg-[#efeefa] text-[#242256]"><x-filament::icon :icon="$block['icon']" class="size-4" /></span>
                <span class="flex min-w-0 flex-1 flex-col"><span class="text-[13px] font-semibold text-[#1d1d2b] dark:text-white">{{ $block['name'] }}</span><span class="truncate text-xs text-[#6b6b80]">{{ $block['fields'] !== '' ? $block['fields'] : 'No fields yet' }}</span></span>
            </div>
        @empty
            <span class="text-xs text-[#6b6b80]">No saved blocks yet.</span>
        @endforelse
    </div>
</aside>
