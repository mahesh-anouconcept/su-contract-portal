{{-- Under the base price boxes, Figma 18:518: what the larger sizes cost extra, and the way to the per-size prices. Escaped output only. --}}
@php($note = $getLivewire()->screen()->basePrice()['note'])
<div class="flex items-center gap-2.5 rounded-lg bg-[#fbfbfc] px-3 py-3" data-test="base-price-note">
    <x-filament::icon icon="heroicon-o-tag" class="size-4 text-[#667085]" />
    <span class="flex-1 text-[13px] leading-[18px] text-[#475467]">{{ $note ?? 'Every size has the same price.' }}</span>
    <button type="button" class="text-[13px] font-medium leading-[18px] text-[#2451c2]" wire:click="showVariantsTab('price')" x-on:click="document.querySelector('[data-test=product-variants]')?.scrollIntoView({behavior: 'smooth'})" data-test="edit-size-prices">Edit size prices</button>
</div>
