{{-- The checkout fields card's header: Add field (opens an empty field inline). --}}
<div class="flex shrink-0 items-center gap-2" data-test="checkout-actions">
    <button type="button" wire:click="addCheckoutField" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]" data-test="add-checkout-field"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add field</button>
</div>
