{{-- The "…" menu of one account (Figma 14:468): the same add, rename, move and deactivate actions, each checked again by the engine. --}}
@if ($canAdd || $canEdit)
    <x-filament::dropdown placement="bottom-end">
        <x-slot name="trigger">
            <button type="button" class="flex size-6 items-center justify-center rounded-md text-[#667085] hover:bg-[#eef0f3]" aria-label="More for {{ $account->name }}"><x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="size-4" /></button>
        </x-slot>
        <x-filament::dropdown.list>
            @if ($canAdd)<x-filament::dropdown.list.item icon="heroicon-m-plus" wire:click="mountAction('addBranch', { account: {{ $account->id }} })">Add branch</x-filament::dropdown.list.item>@endif
            @if ($canEdit)
                <x-filament::dropdown.list.item icon="heroicon-m-pencil-square" wire:click="mountAction('renameAccount', { account: {{ $account->id }} })">Rename</x-filament::dropdown.list.item>
                @if ($account->parent_id !== null)
                    <x-filament::dropdown.list.item icon="heroicon-m-arrows-pointing-out" wire:click="mountAction('moveAccount', { account: {{ $account->id }} })">Move to</x-filament::dropdown.list.item>
                    <x-filament::dropdown.list.item icon="heroicon-m-archive-box" color="danger" wire:click="mountAction('deactivateAccount', { account: {{ $account->id }} })">Deactivate</x-filament::dropdown.list.item>
                @endif
            @endif
        </x-filament::dropdown.list>
    </x-filament::dropdown>
@endif
