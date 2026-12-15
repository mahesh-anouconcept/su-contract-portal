{{-- Decoration, Figma B-07: which product carries which decoration, and whether it must have it. --}}
<div class="flex flex-col gap-3" data-test="decoration-table">
    <div class="flex items-center gap-3">
        <p class="min-w-0 flex-1 text-[13px] text-[#475467]">"Must have" on means the product can't be ordered without its decoration.</p>
        <button type="button" x-on:click="open = ! open" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium text-[#0e1726]" data-test="add-decoration"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add decoration</button>
    </div>
    <div class="overflow-hidden rounded-lg border border-[#e4e7ec]">
        <table class="w-full text-left text-[13px] leading-[18px]">
            <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Product</th><th class="px-3 py-2">Decoration</th><th class="px-3 py-2">Position</th><th class="px-3 py-2">Artwork</th><th class="px-3 py-2">Must have</th></tr></thead>
            <tbody>
                @forelse ($rows as $key => $row)
                    <tr class="border-t border-[#eef0f3]">
                        <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['product'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['decoration'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['position'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['artwork'] ?: '—' }}</td>
                        <td class="px-3 py-2.5"><input type="checkbox" role="switch" wire:model.live="data.decoration.applies.{{ $key }}.mandatory" aria-label="Must have: {{ $row['product'] }}, {{ $row['decoration'] }}" class="size-4 rounded"></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-4 text-[#667085]">No decoration on any product yet. Use Add decoration.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

