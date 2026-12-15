{{-- The products card's header: Add products (opens the inline search) and the Applies now badge. --}}
<div class="flex shrink-0 items-center gap-2" data-test="products-actions">
    @if ($canHistory ?? false)
        <button type="button" wire:click="togglePriceHistory" class="flex h-9 items-center gap-1.5 rounded-lg px-3 text-sm font-medium text-[#0e1726]" data-test="price-history-button"><x-filament::icon icon="heroicon-o-clock" class="size-4" />Price history</button>
    @endif
    @if ($canAdd)
        <button type="button" x-on:click="$dispatch('open-add-product')" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add products</button>
    @endif
    <x-filament::badge color="success" icon="heroicon-m-bolt" size="sm">Applies now</x-filament::badge>
</div>
