{{-- The accounts tree card's header: Import people, Add account (focuses the inline row) and the Applies now badge. --}}
<div class="flex shrink-0 items-center gap-2" data-test="tree-actions">
    @if ($canInvite)
        <button type="button" wire:click="mountAction('importPeople')" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]"><x-filament::icon icon="heroicon-m-arrow-up-tray" class="size-4" />Import people</button>
    @endif
    <button type="button" x-on:click="$root.querySelector('[data-test=add-account-row] input')?.focus()" class="flex h-9 items-center gap-1.5 rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add account</button>
    <x-filament::badge color="success" icon="heroicon-m-bolt" size="sm">Applies now</x-filament::badge>
</div>
