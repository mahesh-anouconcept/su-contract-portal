{{-- Products and prices step: the products the contract sells, picked from the catalogue. The price boxes are the form's own inputs below. --}}
<div data-test="step-products" style="display:flex;flex-direction:column;gap:10px">
    @if (! $see)
        <p style="font-size:13px;color:#667085">You can’t see this contract’s catalogue.</p>
    @else
        <div style="display:flex;align-items:center;gap:10px">
            <span data-test="products-count" style="flex:1;font-size:14px">{{ $count }} {{ $count === 1 ? 'variant' : 'variants' }} sold in this contract</span>
            @if ($canAdd)<x-filament::button color="gray" icon="heroicon-m-plus" wire:click="mountAction('addContractProducts')">Add products</x-filament::button><x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'Picks products from the catalogue. Every variant is added; then set each price below.', theme: $store.theme }" />@endif
        </div>
        @if ($capped)<span style="font-size:12px;color:#667085">The first {{ $count }} variants are shown.</span>@endif
    @endif
</div>
