{{-- Review and publish, Figma B-14: the checklist, one row per group with its state and a link to the group. --}}
<div class="rounded-xl border border-[#e4e7ec] bg-white shadow-sm" data-test="review">
    <div class="flex items-center gap-3 border-b border-[#eef0f3] px-5 py-4">
        <x-filament::icon icon="heroicon-o-check-circle" class="size-5 text-[#667085]" />
        <div class="flex-1">
            <p class="text-[15px] font-medium leading-5 text-[#0e1726]">Checklist</p>
            <p class="text-[13px] leading-[18px] text-[#667085]">Each item links to its group.</p>
        </div>
        @if ($toFix > 0)
            <x-filament::badge color="danger" icon="heroicon-m-exclamation-triangle" size="sm" data-test="review-to-fix">{{ $toFix }} to fix</x-filament::badge>
        @else
            <x-filament::badge color="success" icon="heroicon-m-check" size="sm" data-test="review-clear">Nothing is missing</x-filament::badge>
        @endif
    </div>
    <ul class="flex flex-col divide-y divide-[#eef0f3] px-5" data-test="review-items">
        @foreach ($checklist as $row)
            <li class="flex items-start gap-3 py-3 text-sm" data-group="{{ $row['group'] }}">
                @if ($row['reasons'] === [])
                    <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 size-4 shrink-0 text-[#1f7a42]" />
                @else
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-4 shrink-0 text-[#b42318]" />
                @endif
                <div class="min-w-0 flex-1">
                    <p class="font-medium leading-5 {{ $row['reasons'] === [] ? 'text-[#0e1726]' : 'text-[#b42318]' }}">{{ $row['label'] }}</p>
                    @forelse ($row['reasons'] as $reason)
                        <p class="text-[13px] leading-[18px] text-[#475467]">{{ $reason }}</p>
                    @empty
                        <p class="text-[13px] leading-[18px] text-[#667085]">{{ $row['line'] }}</p>
                    @endforelse
                </div>
                <button type="button" wire:click="goTo('{{ $row['group'] }}')" class="shrink-0 text-[13px] font-medium text-[#2451c2] hover:underline">Go to {{ $row['label'] }}</button>
            </li>
        @endforeach
    </ul>
</div>
