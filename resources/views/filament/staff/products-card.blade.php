{{-- Products and contract prices, Figma B-07: the sold variants with their base and contract prices, typed in the grid and applied together with a reason. Shared by the editor and the contract's Catalogue tab. --}}
<div class="flex flex-col gap-4" data-test="products-card" x-data="{ adding: false }" x-on:open-add-product.window="adding = true; $nextTick(() => $refs.productSearch?.focus())">
    @if (! $canSee)
        <p class="rounded-lg bg-[#f6f7f9] px-3.5 py-2.5 text-[13px] text-[#667085]">The catalogue needs the contract catalogue permission.</p>
    @else
        @if ($canAdd)
            <div x-show="adding" x-cloak class="flex flex-col gap-2" data-test="add-product-row">
                <input type="text" x-ref="productSearch" wire:model.live.debounce.300ms="productSearch" placeholder="Search the catalogue by name or SKU, then choose a product to add" aria-label="Add a product" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm" x-on:keydown.escape="adding = false">
                @foreach ($found as $id => $name)
                    <button type="button" wire:click="addProductToContract({{ $id }})" class="flex items-center gap-2 rounded-lg border border-[#e4e7ec] px-3 py-2 text-left text-sm hover:bg-[#f6f7f9]" data-test="add-product-{{ $id }}"><x-filament::icon icon="heroicon-m-plus" class="size-4 text-[#2451c2]" />{{ $name }}</button>
                @endforeach
                @if ($search !== '' && $found === [])
                    <p class="text-[13px] text-[#667085]">No other product matches.</p>
                @endif
            </div>
        @endif
        @if ($showHistory)
            <div class="flex flex-col gap-2 rounded-xl border border-[#e4e7ec] bg-[#fafbfc] p-4" data-test="price-history">
                <p class="text-[15px] font-semibold text-[#0e1726]">Price history</p>
                @forelse ($history as $entry)
                    <p class="rounded-lg bg-white px-3 py-2 text-[13px] leading-[18px] text-[#344054]" data-test="history-row">{{ $entry['when'] }} · <span class="font-medium">{{ $entry['what'] }}</span> · {{ $entry['before'] }} → {{ $entry['after'] }}@if ($entry['reason'] !== '') · {{ $entry['reason'] }}@endif · {{ $entry['who'] }}</p>
                @empty
                    <p class="text-[13px] text-[#667085]">No price changes yet.</p>
                @endforelse
            </div>
        @endif
        <div class="flex items-center gap-3">
            <input type="search" wire:model.live.debounce.300ms="productFilter" placeholder="Search {{ $productCount }} {{ $productCount === 1 ? 'product' : 'products' }}" aria-label="Search the contract's products" class="h-10 min-w-0 flex-1 rounded-lg border border-[#d0d5dd] px-3 text-sm">
            <label class="flex shrink-0 items-center gap-2 text-sm text-[#98a2b3]" data-test="placeholder-category-filter">Category: <select disabled aria-disabled="true" class="h-10 cursor-not-allowed rounded-lg border border-[#e4e7ec] bg-[#f6f7f9] px-3 text-sm"><option>All</option></select><x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></label>
        </div>
        <div class="grid items-start gap-4 {{ $changes !== [] ? 'lg:grid-cols-[minmax(0,1fr)_320px]' : '' }}">
            <div class="overflow-hidden rounded-lg border border-[#e4e7ec]">
                <table class="w-full text-left text-[13px] leading-[18px]" data-test="product-rows">
                    <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Product</th><th class="px-3 py-2">Sizes</th><th class="px-3 py-2">Base</th><th class="px-3 py-2">Contract price</th><th class="px-3 py-2"></th></tr></thead>
                    <tbody>
                        @forelse ($rows as $row)
                            @php($open = in_array($row['id'], $expanded, true))
                            <tr class="border-t border-[#eef0f3] {{ $row['pending'] ? 'bg-[#fff8eb]' : '' }}" data-product="{{ $row['id'] }}">
                                <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['product'] }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['sizes'] }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['base'] ?? '—' }}</td>
                                <td class="px-3 py-2.5">
                                    @if ($row['varies'] && ! $row['pending'])
                                        <button type="button" wire:click="toggleProductRow({{ $row['id'] }})" class="rounded-lg border border-[#d0d5dd] px-2.5 py-1 text-sm font-medium text-[#344054]" data-test="varies-{{ $row['id'] }}">Varies {{ $open ? '▴' : '▾' }}</button>
                                    @elseif ($canPrice)
                                        <input type="text" inputmode="decimal" wire:key="price-{{ $row['id'] }}-{{ $this->priceEpoch }}" value="{{ $row['typed'] ?? $row['price'] }}" placeholder="Base price" aria-label="Contract price for {{ $row['product'] }}" x-on:change="$wire.stageProductRowPrice({{ $row['id'] }}, $event.target.value)" class="h-8 w-28 rounded-lg border px-2 text-sm {{ $row['error'] ? 'border-[#b42318]' : 'border-[#d0d5dd]' }}">
                                        @if ($row['error'])<p class="mt-1 text-xs text-[#b42318]">{{ $row['error'] }}</p>@endif
                                    @else
                                        {{ $row['price'] !== null ? '$'.$row['price'] : 'Base price' }}
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-right">
                                    @if ($canAdd)
                                        <div class="relative inline-block" x-data="{ menu: false }" x-on:click.outside="menu = false">
                                            <button type="button" x-on:click="menu = ! menu" class="px-1.5 text-[#667085]" aria-label="More for {{ $row['product'] }}" data-test="row-menu-{{ $row['id'] }}"><x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="size-5" /></button>
                                            <div x-show="menu" x-cloak class="absolute right-0 z-10 mt-1 w-40 rounded-lg border border-[#e4e7ec] bg-white py-1 text-left shadow-lg">
                                                <button type="button" wire:click="removeProductFromContract({{ $row['id'] }})" wire:confirm="Stop selling this product in this contract? Its contract prices are removed too." class="block w-full px-3 py-1.5 text-left text-sm text-[#b42318] hover:bg-[#f6f7f9]" data-test="stop-selling-{{ $row['id'] }}">Stop selling</button>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                            @if ($open || ($row['varies'] && $row['pending']))
                                @foreach ($row['variants'] as $variant)
                                    <tr class="bg-[#fafbfc]" data-variant="{{ $variant['id'] }}">
                                        <td class="py-2 pl-8 pr-3 text-[#667085]" colspan="2">{{ $variant['option'] }}</td>
                                        <td class="px-3 py-2 text-[#475467]">{{ $variant['base'] ?? '—' }}</td>
                                        <td class="px-3 py-2" colspan="2">
                                            @if ($canPrice)
                                                <input type="text" inputmode="decimal" wire:key="price-v{{ $variant['id'] }}-{{ $this->priceEpoch }}" value="{{ $variant['typed'] ?? $variant['price'] }}" placeholder="Base price" aria-label="Contract price for {{ $row['product'] }} {{ $variant['option'] }}" x-on:change="$wire.stageProductPrice({{ $variant['id'] }}, $event.target.value)" class="h-8 w-28 rounded-lg border px-2 text-sm {{ $variant['error'] ? 'border-[#b42318]' : 'border-[#d0d5dd]' }}">
                                            @else
                                                {{ $variant['price'] !== null ? '$'.$variant['price'] : 'Base price' }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            @endif
                        @empty
                            <tr><td colspan="5" class="px-3 py-4 text-[#667085]">No products yet. Use Add products to choose from the catalogue.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($changes !== [])
                <div class="flex flex-col gap-3 rounded-xl border-2 border-[#242256] bg-white p-4" data-test="price-panel">
                    <p class="text-[15px] font-semibold text-[#0e1726]">Apply {{ count($changes) }} price {{ count($changes) === 1 ? 'change' : 'changes' }}</p>
                    @foreach ($changes as $change)
                        <p class="rounded-lg bg-[#f6f7f9] px-3 py-2 text-[13px] text-[#344054]">{{ $change['label'] }}<br>Before {{ $change['before'] !== null ? '$'.$change['before'] : 'base price' }} → After ${{ $change['after'] }}</p>
                    @endforeach
                    <div class="flex flex-col gap-1" data-test="placeholder-effective-date"><span class="flex items-center gap-2 text-sm font-medium text-[#0e1726]">Effective date <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></span><input type="text" disabled aria-disabled="true" value="{{ now('Australia/Sydney')->format('d/m/Y') }} (today)" class="h-9 cursor-not-allowed rounded-lg border border-[#e4e7ec] bg-[#f6f7f9] px-3 text-sm text-[#98a2b3]"><span class="text-xs text-[#667085]">A price applies as soon as it is applied. Choosing a later date is not available yet.</span></div>
                    <label class="text-sm font-medium text-[#0e1726]" for="price-reason">Reason (required)</label>
                    <input id="price-reason" type="text" wire:model="priceReason" maxlength="200" placeholder="Agreed in the 2027 price review" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm">
                    @error('priceReason')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror
                    <p class="text-xs text-[#667085]">Kept in the price history and the audit log.</p>
                    <div class="flex gap-2">
                        <button type="button" wire:click="discardPriceChanges" class="h-9 flex-1 rounded-lg border border-[#d0d5dd] bg-white text-sm font-medium text-[#0e1726]">Discard</button>
                        <button type="button" wire:click="applyPriceChanges" class="h-9 flex-1 rounded-lg bg-[#242256] text-sm font-medium text-white" data-test="apply-prices">Apply change</button>
                    </div>
                </div>
            @endif
        </div>
        @if ($total > count($rows))
            <p class="text-[13px] text-[#667085]">Showing {{ count($rows) }} of {{ $total }} products. Search to narrow the list.</p>
        @endif
        @if ($unpublished)
            <p class="flex items-center gap-2 rounded-lg bg-[#eef4ff] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#2451c2]"><x-filament::icon icon="heroicon-o-information-circle" class="size-4 shrink-0" />Before the first publish, prices are held: the shop is not open. After publish, an applied price is live at once.</p>
        @endif
    @endif
</div>
