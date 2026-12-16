{{-- Decoration, Figma B-07: which product carries which decoration, and whether it must have it. --}}
<div class="flex flex-col gap-3" data-test="decoration-table" x-data="{ adding: false }">
    <div class="flex items-center gap-3">
        <p class="min-w-0 flex-1 text-[13px] text-[#475467]">"Must have" on means the product can't be ordered without its decoration.</p>
        <button type="button" x-on:click="adding = ! adding" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]" data-test="add-decoration"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add decoration</button>
    </div>
    <div class="overflow-hidden rounded-lg border border-[#e4e7ec]">
        <table class="w-full text-left text-[13px] leading-[18px]">
            <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Product</th><th class="px-3 py-2">Decoration</th><th class="px-3 py-2">Position</th><th class="px-3 py-2">Artwork</th><th class="px-3 py-2">Must have</th></tr></thead>
            <tbody>
                <tr x-show="adding" x-cloak class="border-t border-[#eef0f3] bg-[#fafbfc]" data-test="add-decoration-row">
                    <td class="px-3 py-2 align-top"><select wire:model="newDecoration.product_id" aria-label="Product" class="h-9 w-full rounded-lg border px-2 text-sm {{ isset($errors['product_id']) ? 'border-[#d92d20]' : 'border-[#d0d5dd]' }}"><option value="">Choose a product</option>@foreach ($products as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@isset($errors['product_id'])<p class="mt-1 text-xs text-[#b42318]">{{ $errors['product_id'] }}</p>@endisset</td>
                    <td class="px-3 py-2 align-top"><input type="text" wire:model="newDecoration.name" maxlength="100" aria-label="Decoration" placeholder="Company logo" class="h-9 w-full rounded-lg border px-2 text-sm {{ isset($errors['name']) ? 'border-[#d92d20]' : 'border-[#d0d5dd]' }}">@isset($errors['name'])<p class="mt-1 text-xs text-[#b42318]">{{ $errors['name'] }}</p>@endisset</td>
                    <td class="px-3 py-2 align-top"><select wire:model="newDecoration.position" aria-label="Position" class="h-9 w-full rounded-lg border border-[#d0d5dd] px-2 text-sm">@foreach ($positions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></td>
                    <td class="px-3 py-2 align-top"><input type="text" wire:model="newDecoration.artwork" maxlength="100" aria-label="Artwork" placeholder="Artwork reference" class="h-9 w-full rounded-lg border border-[#d0d5dd] px-2 text-sm"></td>
                    <td class="px-3 py-2 align-top"><x-filament::button type="button" size="sm" wire:click="addDecorationRow" data-test="save-decoration-row">Add</x-filament::button></td>
                </tr>
                @forelse ($rows as $key => $row)
                    <tr class="border-t border-[#eef0f3]">
                        <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['product'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['decoration'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['position'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['artwork'] ?: '—' }}</td>
                        <td class="px-3 py-2.5">@if (is_int($key))<input type="checkbox" role="switch" wire:model.live="data.decoration.applies.{{ $key }}.mandatory" aria-label="Must have: {{ $row['product'] }}, {{ $row['decoration'] }}" class="size-4 rounded">@else<span class="text-[#667085]">—</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-4 text-[#667085]">No decoration on any product yet. Use Add decoration.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <button type="button" x-on:click="open = ! open" class="self-start text-[13px] font-medium text-[#2451c2]" data-test="edit-decoration-list">Edit the full list of decorations and products</button>
</div>
