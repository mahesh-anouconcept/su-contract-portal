{{-- In contracts, Figma 18:579: which contracts sell this product. A person who can see the contract catalogue sees it. Escaped output only. --}}
@php($contracts = $getLivewire()->screen()->contracts())
@if ($contracts !== [])
<section class="flex flex-col gap-3 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-contracts" aria-label="In contracts">
    <div class="flex items-center gap-2">
        <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">In contracts</h2>
        <a href="{{ \App\Filament\Staff\Pages\ContractCatalogue::getUrl() }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2]" data-test="contracts-add">Add to contract</a>
    </div>
    <ul class="flex flex-col gap-2.5">
        @foreach ($contracts as $contract)
            <li class="flex items-center gap-2.5" data-test="product-contract">
                <span class="flex size-6 shrink-0 items-center justify-center rounded-md text-[11px] font-semibold leading-4 text-white" style="background: {{ $contract['tile'] }}" aria-hidden="true">{{ $contract['initials'] }}</span>
                <a href="{{ $contract['url'] }}" class="flex min-w-0 flex-1 flex-col">
                    <span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $contract['name'] }}</span>
                    <span class="text-xs font-medium leading-4 text-[#667085]">{{ $contract['selling'] ? ($contract['price'] !== null ? $contract['price'].' contract price' : 'Base price') : 'Not in this contract' }}</span>
                </a>
                <span @class(['relative h-5 w-[34px] shrink-0 rounded-full', 'bg-[#242256]' => $contract['selling'], 'bg-[#d0d5dd]' => ! $contract['selling']]) role="img" aria-label="{{ $contract['selling'] ? 'Sold in this contract' : 'Not sold in this contract' }}">
                    <span @class(['absolute top-0.5 size-4 rounded-full bg-white shadow', 'right-0.5' => $contract['selling'], 'left-0.5' => ! $contract['selling']])></span>
                </span>
            </li>
        @endforeach
    </ul>
    <p class="text-xs font-medium leading-4 text-[#667085]">Choose what each contract sells on its price list. Turning a product off there hides it for that contract. Existing orders are not changed.</p>
</section>
@endif
