{{-- Variant grid, Figma 18:396: size down, colour across. Stock, Price and SKU views. Escaped output only. --}}
@php
    $screen = $getLivewire()->screen();
    $grid = $screen->grid();
    $count = $screen->variantCount();
    $canStock = \Illuminate\Support\Facades\Gate::allows('Update:ProductStock');
    $canPrice = \Illuminate\Support\Facades\Gate::allows('Update:ProductVariant');
    $canSku = \Illuminate\Support\Facades\Gate::allows('Update:ProductVariant');
    $cell = 'flex h-full min-w-0 flex-1 items-center gap-1.5 border-l border-[#eef0f3] px-3.5';
    $tab = $getLivewire()->variantsTab;
    $low = \App\Filament\Staff\Resources\Products\ProductScreen::LOW_STOCK_BELOW;
@endphp
<section class="flex flex-col gap-3 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-variants" aria-label="Variants">
    <div class="flex items-center gap-2">
        <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">Variants · {{ $count }}</h2>
        <div class="flex items-start gap-0.5 rounded-lg bg-[#eef0f3] p-0.5" role="tablist">
            @foreach (['stock' => 'Stock', 'price' => 'Price', 'sku' => 'SKU'] as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="showVariantsTab('{{ $key }}')" class="flex h-[26px] items-center rounded-md px-2.5 text-xs font-medium leading-4 {{ $tab === $key ? 'bg-white text-[#0e1726] shadow-[0_1px_2px_#1018280d]' : 'text-[#475467]' }}" data-test="variants-tab-{{ $key }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>
    <p class="text-xs font-medium leading-4 text-[#667085]">{{ $grid['columnOption'] === '' ? $grid['rowOption'].' down.' : $grid['rowOption'].' down, '.mb_strtolower($grid['columnOption']).' across.' }} Click a cell to edit.</p>
    @if ($count === 0)
        <p class="rounded-[10px] border border-dashed border-[#d0d5dd] p-4 text-[13px] leading-[18px] text-[#667085]">This product has no variants yet. Use “Edit all variants” below to add the first one.</p>
    @else
        <div class="flex flex-col overflow-hidden rounded-[10px] border border-[#e4e7ec]" data-test="variant-grid">
            <div class="flex h-10 items-center border-b border-[#e4e7ec] bg-[#fbfbfc]">
                <div class="w-[110px] shrink-0 px-3.5 text-xs font-medium leading-4 text-[#475467]">{{ $grid['rowOption'] }}</div>
                @foreach ($grid['columns'] as $columnIndex => $column)
                    <div class="{{ $cell }}">@if (($grid['swatches'][$columnIndex] ?? null) !== null)<span class="size-3 shrink-0 rounded-full border border-[#d0d5dd]" style="background: {{ $grid['swatches'][$columnIndex] }}" data-test="column-swatch"></span>@endif<span class="text-xs font-medium leading-4 text-[#0e1726]">{{ $column === '' ? 'All' : $column }}</span></div>
                @endforeach
            </div>
            @foreach ($grid['rows'] as $row)
                <div class="flex h-11 items-center {{ $loop->last ? '' : 'border-b border-[#eef0f3]' }}" data-test="variant-row">
                    <div class="w-[110px] shrink-0 px-3.5 text-[13px] leading-[18px] text-[#0e1726]">{{ $row['label'] === '' ? 'Variant' : $row['label'] }}</div>
                    @foreach ($row['cells'] as $c)
                        @if ($c === null)
                            <div class="{{ $cell }} text-xs font-medium leading-4 text-[#98a2b3]">Not made</div>
                        @else
                            <div class="{{ $cell }} {{ $c['state'] === 'out' ? 'bg-[#fef1f1]' : ($c['state'] === 'low' ? 'bg-[#fff7e6]' : '') }} focus-within:ring-2 focus-within:ring-inset focus-within:ring-[#3a6ff0]" data-test="variant-cell" data-variant="{{ $c['id'] }}">
                                @if ($tab === 'stock')
                                    <div class="flex min-w-0 flex-1 items-center gap-1.5">
                                        @if ($canStock)
                                            <input type="number" min="0" step="1" value="{{ $c['stock'] }}" wire:change="setStock({{ $c['id'] }}, $event.target.value)" aria-label="Stock for {{ $c['sku'] }}" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[13px] leading-[18px] focus:ring-0 {{ $c['state'] === 'out' ? 'text-[#b42323]' : ($c['state'] === 'low' ? 'text-[#a15c07]' : 'text-[#0e1726]') }}" data-test="stock-input">
                                        @else
                                            <span class="flex-1 text-[13px] leading-[18px] text-[#0e1726]">{{ $c['stock'] }}</span>
                                        @endif
                                        <span class="shrink-0 text-xs font-medium leading-4 {{ $c['state'] === 'out' ? 'text-[#b42323]' : ($c['state'] === 'low' ? 'text-[#a15c07]' : 'text-[#667085]') }}">{{ $c['selling'] === 'unavailable' ? 'Unavailable' : ($c['selling'] === 'warehouse' ? 'Warehouse' : ['in' => 'in stock', 'low' => 'Low', 'out' => 'Out'][$c['state']]) }}</span>
                                    </div>
                                @elseif ($tab === 'price')
                                    @if ($canPrice)
                                        <input type="text" inputmode="decimal" maxlength="10" value="{{ $c['priceCents'] === null ? '' : \App\Lunar\Staff\Cents::decimal($c['priceCents']) }}" placeholder="0.00" wire:change="setVariantPrice({{ $c['id'] }}, $event.target.value)" aria-label="Price for {{ $c['sku'] }}" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[13px] leading-[18px] text-[#0e1726] focus:ring-0" data-test="price-input">
                                    @else
                                        <span class="flex-1 text-[13px] leading-[18px] text-[#0e1726]">{{ $c['price'] ?? 'No base price' }}</span>
                                    @endif
                                @else
                                    @if ($canSku)
                                        <input type="text" maxlength="255" value="{{ $c['sku'] }}" wire:change="setSku({{ $c['id'] }}, $event.target.value)" aria-label="SKU" class="min-w-0 flex-1 border-0 bg-transparent p-0 font-mono text-xs leading-4 text-[#0e1726] focus:ring-0" data-test="sku-input">
                                    @else
                                        <span class="flex-1 font-mono text-xs leading-4 text-[#0e1726]">{{ $c['sku'] }}</span>
                                    @endif
                                @endif
                            </div>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
    <div class="flex items-center gap-3">
        <p class="flex-1 text-xs font-medium leading-4 text-[#667085]" data-test="low-stock-note">Low-stock alert below {{ $low }} · {{ $grid['low'] }} {{ $grid['low'] === 1 ? 'variant' : 'variants' }} low · {{ $grid['out'] }} out of stock</p>
        <button type="button" wire:click="$toggle('editingVariants')" class="flex h-[30px] items-center gap-1.5 rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] shadow-[0_1px_1px_#1018280d]" data-test="edit-all-variants">
            <x-filament::icon icon="heroicon-m-bars-3-bottom-left" class="size-4" />Edit all variants
        </button>
    </div>
</section>
