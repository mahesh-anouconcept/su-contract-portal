{{-- Review and publish: what is still missing, with a link to the group that holds it. --}}
<div class="flex flex-col gap-3" data-test="review">
    <div class="rounded-xl border border-[#e4e7ec] bg-white px-5 py-4 shadow-sm">
        <p class="text-[15px] font-medium leading-5 text-[#0e1726]">Checklist</p>
        @if ($items === [])
            <p class="mt-2 flex items-center gap-2 text-sm text-[#1f7a42]" data-test="review-clear"><x-filament::icon icon="heroicon-m-check-circle" class="size-4" />Nothing is missing.</p>
        @else
            <ul class="mt-2 flex flex-col divide-y divide-[#eef0f3]" data-test="review-items">
                @foreach ($items as $item)
                    <li class="flex items-center gap-3 py-2 text-sm">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-4 shrink-0 text-[#a15c07]" />
                        <span class="flex-1 text-[#344054]"><span class="font-medium">{{ $item['label'] }}:</span> {{ $item['reason'] }}</span>
                        <button type="button" wire:click="goTo('{{ $item['group'] }}')" class="text-[13px] font-medium text-[#242256] hover:underline">Go to {{ $item['label'] }}</button>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    <p class="text-[13px] leading-[18px] text-[#667085]">Publishing moves into this page in a coming step. Until then, use Check and publish in the current editor.</p>
</div>
