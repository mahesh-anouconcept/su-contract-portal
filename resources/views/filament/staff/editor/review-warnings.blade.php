@if ($spend)
    <div class="mb-4 rounded-xl border border-[#f5c36b] bg-[#fff7e6] px-5 py-4 text-sm text-[#a15c07]" data-test="spend-warning">
        <p class="flex items-center gap-2 font-medium"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-4" />No spending limit for some people</p>
        <p class="mt-1 leading-5">{{ $client }} pays, orders need no approval, and no allowance exists. A person can order without any limit.</p>
        <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[13px] font-medium">
            <button type="button" wire:click="goTo('ordering')" class="text-[#2451c2] hover:underline">Add an approval rule (Ordering)</button>
            <button type="button" wire:click="goTo('ordering')" class="text-[#2451c2] hover:underline">Add an allowance (Ordering)</button>
        </p>
    </div>
@endif
@if ($scheduled)
    <div class="mb-4 rounded-xl border border-[#b2ccff] bg-[#eef4ff] px-5 py-4 text-sm text-[#1849a9]" data-test="scheduled-banner">
        <p class="flex items-center gap-2 font-medium"><x-filament::icon icon="heroicon-o-clock" class="size-4" />A version is scheduled for {{ $scheduled }}</p>
        <p class="mt-1 leading-5">Publishing now replaces the version scheduled for {{ $scheduled }}. You will be asked to confirm.</p>
    </div>
@endif
