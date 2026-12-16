{{-- Checkout fields, Figma B-08: one row per field with a drag handle, its name, a one-line summary and a menu. Editing opens under the row. --}}
@php($isNew = $editing !== null && $editing >= count($rows))
<div class="flex flex-col gap-2" data-test="checkout-fields">
    <div class="flex flex-col gap-2" x-sortable x-on:end.stop="$wire.moveCheckoutField(Number($event.item.getAttribute('x-sortable-item')), $event.newIndex)" data-sortable-animation-duration="150">
        @foreach ($rows as $row)
            <div x-sortable-item="{{ $row['index'] }}" class="flex flex-col gap-2 rounded-xl bg-[#f6f7f9] px-4 py-3" data-field="{{ $row['index'] }}">
                <div class="flex items-center gap-3">
                    <span x-sortable-handle class="cursor-grab text-[#98a2b3]" aria-label="Drag to reorder"><x-filament::icon icon="heroicon-m-bars-3" class="size-4" /></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium leading-5 text-[#0e1726]">{{ $row['label'] }}</p>
                        <p class="text-[13px] leading-[18px] text-[#475467]">{{ $row['line'] }}</p>
                    </div>
                    @if ($canEdit)
                        <div class="relative" x-data="{ menu: false }" x-on:click.outside="menu = false">
                            <button type="button" x-on:click="menu = ! menu" class="px-1.5 text-[#667085]" aria-label="More for {{ $row['label'] }}" data-test="field-menu-{{ $row['index'] }}"><x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="size-5" /></button>
                            <div x-show="menu" x-cloak class="absolute right-0 z-10 mt-1 w-36 rounded-lg border border-[#e4e7ec] bg-white py-1 text-left shadow-lg">
                                <button type="button" wire:click="editCheckoutField({{ $row['index'] }})" x-on:click="menu = false" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-[#f6f7f9]" data-test="edit-field-{{ $row['index'] }}">Edit</button>
                                <button type="button" wire:click="removeCheckoutField({{ $row['index'] }})" wire:confirm="Remove this field?" class="block w-full px-3 py-1.5 text-left text-sm text-[#b42318] hover:bg-[#f6f7f9]" data-test="remove-field-{{ $row['index'] }}">Remove</button>
                            </div>
                        </div>
                    @endif
                </div>
                @if ($editing === $row['index'])
                    @include('filament.staff.editor.checkout-field-form')
                @endif
            </div>
        @endforeach
    </div>
    @if ($rows === [] && ! $isNew)
        <p class="text-[13px] text-[#667085]">No checkout fields yet. Use Add field.</p>
    @endif
    @if ($isNew)
        <div class="flex flex-col gap-2 rounded-xl bg-[#f6f7f9] px-4 py-3">@include('filament.staff.editor.checkout-field-form')</div>
    @endif
</div>
