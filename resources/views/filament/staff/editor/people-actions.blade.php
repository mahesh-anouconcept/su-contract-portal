{{-- The People card's header: Import spreadsheet, Add people (opens the inline row) and the Applies now badge. --}}
<div class="flex shrink-0 items-center gap-2" data-test="people-actions">
    @if ($canInvite)
        <button type="button" wire:click="mountAction('importPeople')" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]"><x-filament::icon icon="heroicon-m-arrow-up-tray" class="size-4" />Import spreadsheet</button>
        <button type="button" x-on:click="$dispatch('open-add-person')" class="flex h-9 items-center gap-1.5 rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add people</button>
    @endif
    <x-filament::badge color="success" icon="heroicon-m-bolt" size="sm">Applies now</x-filament::badge>
</div>
