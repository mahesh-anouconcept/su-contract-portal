{{-- Reasons people can choose, Figma B-11: chips, each removable, and an inline row to add one. --}}
<div class="flex flex-col gap-3" data-test="return-reasons" x-data="{ adding: false }">
    <p class="text-sm font-medium text-[#0e1726]">Reasons people can choose</p>
    <div class="flex flex-wrap items-center gap-2">
        @foreach ($reasons as $i => $reason)
            <span class="inline-flex items-center gap-1 rounded-full bg-[#eef0f3] py-0.5 pl-2.5 pr-1.5 text-xs font-medium text-[#344054]">{{ $reason }}<button type="button" wire:click="removeReturnReason({{ $i }})" class="text-[#667085] hover:text-[#b42318]" aria-label="Remove {{ $reason }}"><x-filament::icon icon="heroicon-m-x-mark" class="size-3.5" /></button></span>
        @endforeach
        <span class="flex-1"></span>
        <button type="button" x-show="! adding" x-on:click="adding = true; $nextTick(() => $refs.reason.focus())" class="flex items-center gap-1.5 text-sm font-medium text-[#0e1726]" data-test="add-reason"><x-filament::icon icon="heroicon-m-plus" class="size-4" />Add reason</button>
    </div>
    <form x-show="adding" x-cloak wire:submit="addReturnReason" x-on:keydown.escape="adding = false" data-test="add-reason-row"><input type="text" x-ref="reason" wire:model="newReason" maxlength="100" placeholder="A reason, then Enter" aria-label="New return reason" class="h-9 w-full rounded-lg border border-[#d0d5dd] px-3 text-sm"></form>
</div>
