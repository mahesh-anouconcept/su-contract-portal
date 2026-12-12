{{-- Step footer, Figma 14:1024: Back, the saved note, and one primary action. --}}
<div class="flex items-center gap-3 rounded-xl border border-[#e4e7ec] bg-white px-5 py-3.5 shadow-[0_1px_2px_#1018280a,0_1px_3px_#1018280f] dark:border-white/10 dark:bg-gray-900" data-test="setup-footer">
    <a href="{{ $back }}" wire:navigate class="flex h-9 items-center gap-1.5 rounded-lg px-3.5 text-sm font-medium leading-5 text-[#0e1726] hover:bg-[#f6f7f9] dark:text-white"><x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />Back</a>
    <p class="flex-1 text-[13px] leading-[18px] text-[#667085]">Your progress is saved as you go. You can leave and come back.</p>
    @if ($saveClient)
        <button type="button" wire:click="saveClient" class="flex h-9 items-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium leading-5 text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">Save client</button>
    @endif
    @if ($next && $nextLabel)
        <a href="{{ $next }}" wire:navigate class="flex h-9 items-center gap-1.5 rounded-lg bg-[#242256] px-3.5 text-sm font-medium leading-5 text-white shadow-[0_1px_1px_#1018280d] hover:bg-[#302d73]"><x-filament::icon icon="heroicon-m-arrow-right" class="size-4" />{{ $nextLabel }}</a>
    @endif
</div>
