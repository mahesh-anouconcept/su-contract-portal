{{-- The allowance groups card's header: Add group (opens the inline row) and the Applies now badge. --}}
<div class="flex shrink-0 items-center gap-2" data-test="entitlements-actions">
    @if ($canSet)
        <button type="button" x-on:click="$dispatch('open-add-group')" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add group</button>
    @endif
    <x-filament::badge color="success" icon="heroicon-m-bolt" size="sm">Applies now</x-filament::badge>
</div>
