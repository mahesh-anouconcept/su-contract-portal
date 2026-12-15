{{-- Builder top bar, Figma 15:778: Exit, tile, title and step line, Versions, Preview portal, Save and continue. --}}
<header class="flex h-[60px] items-center gap-3.5 border-b border-[#e4e7ec] bg-white px-5 dark:border-white/10 dark:bg-gray-900" data-test="builder-topbar">
    <a href="{{ $exitUrl }}" class="flex h-[34px] items-center gap-1.5 rounded-lg border border-[#e4e7ec] px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] hover:bg-[#f6f7f9] dark:text-white"><x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />Exit</a>
    @if ($back)<a href="{{ $back['url'] }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline" data-test="back-to-editor">{{ $back['label'] }}</a>@endif
    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg text-xs font-medium leading-4 text-white" style="background: {{ $tile }}" aria-hidden="true">{{ $initials }}</span>
    <div class="flex min-w-0 flex-1 flex-col">
        <h1 class="truncate text-sm font-medium leading-5 text-[#0e1726] dark:text-white">{{ $contract->name }} · Contract rules</h1>
        <p class="truncate text-xs font-medium leading-4 text-[#667085]">{{ $subline }}</p>
    </div>
    @if ($canSave)
        <button type="button" wire:click="discardChanges" wire:confirm="Throw away every unsaved change?" title="Undo unsaved changes" aria-label="Undo unsaved changes" class="flex size-9 items-center justify-center rounded-lg border border-[#e4e7ec] text-[#475467] hover:bg-[#f6f7f9]"><x-filament::icon icon="heroicon-m-arrow-uturn-left" class="size-4" /></button>
    @endif
    @if ($versionsUrl)
        <a href="{{ $versionsUrl }}" class="flex h-9 items-center gap-1.5 rounded-lg px-3.5 text-sm font-medium leading-5 text-[#0e1726] hover:bg-[#f6f7f9] dark:text-white"><x-filament::icon icon="heroicon-m-clock" class="size-4" />Versions</a>
    @endif
    <x-filament::actions :actions="$actions" />
    @if ($canSave)
        <button type="button" wire:click="saveAndContinue" class="flex h-9 items-center gap-1.5 rounded-lg bg-[#242256] px-3.5 text-sm font-medium leading-5 text-white shadow-[0_1px_1px_#1018280d] hover:bg-[#302d73]"><x-filament::icon icon="heroicon-m-arrow-right" class="size-4" />Save and continue</button>
    @endif
</header>
