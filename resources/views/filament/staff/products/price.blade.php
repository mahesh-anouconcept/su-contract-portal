{{-- Base price, Figma 18:518. Shown for reference: no contract price is applied here. Escaped output only. --}}
@php($base = $getLivewire()->screen()->basePrice())
<section class="flex flex-col gap-3 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-base-price" aria-label="Base price">
    <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">Base price</h2>
    <p class="text-xs font-medium leading-4 text-[#667085]">Used by any contract that has no price of its own. Contract prices are set in each contract’s price list.</p>
    <div class="grid gap-3 sm:grid-cols-3">
        <div class="flex flex-col gap-1.5">
            <span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">Price (inc GST)</span>
            <div class="flex h-9 items-center rounded-lg border border-[#d0d5dd] bg-[#fbfbfc] px-3 text-sm leading-5 text-[#0e1726]" data-test="base-price">{{ $base['price'] ?? 'Not set' }}</div>
            <span class="text-xs font-medium leading-4 text-[#667085]">Reference only</span>
        </div>
    </div>
    @if ($base['note'])
        <div class="flex items-center gap-2.5 rounded-lg bg-[#fbfbfc] px-3 py-3" data-test="base-price-note">
            <x-filament::icon icon="heroicon-o-tag" class="size-4 text-[#667085]" />
            <span class="flex-1 text-[13px] leading-[18px] text-[#475467]">{{ $base['note'] }}</span>
        </div>
    @endif
</section>
