{{-- Blueprint top bar (the approved mock): back, tile, contract name, status, step, and the save state. --}}
<header class="flex min-h-[60px] flex-wrap items-center gap-3.5 border-b border-[#e6e6ee] bg-white px-5 py-2 dark:border-white/10 dark:bg-gray-900" data-test="blueprint-topbar">
    <a href="{{ $exitUrl }}" class="flex h-[34px] items-center gap-1.5 rounded-lg border border-[#e6e6ee] px-2.5 text-[13px] font-medium text-[#1d1d2b] hover:bg-[#f6f6f9] dark:text-white"><x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />Back</a>
    <span class="flex size-[30px] shrink-0 items-center justify-center rounded-lg text-xs font-bold text-white" style="background: {{ $tile }}" aria-hidden="true">SU</span>
    <h1 class="text-lg font-semibold text-[#1d1d2b] dark:text-white">{{ $contract->name }}</h1>
    <span class="rounded-full bg-[#ececf2] px-2 py-0.5 text-xs text-[#6b6b80]">{{ $status }}</span>
    <span class="rounded-full bg-[#ececf2] px-2 py-0.5 text-xs text-[#6b6b80]">Step 1 of 2: Blueprint</span>
    <div class="ml-auto flex items-center gap-3 text-[13px] text-[#6b6b80]" role="status" aria-live="polite" data-test="blueprint-save-state">
        @if ($notice !== '')
            <span class="text-[#b42318]" data-test="blueprint-notice">{{ $notice }}</span>
            <button type="button" wire:click="reload" class="rounded-lg border border-[#e6e6ee] px-2.5 py-1 text-[13px] font-medium text-[#1d1d2b] hover:bg-[#f6f6f9] dark:text-white">Reload</button>
        @else
            <span wire:loading.remove wire:target="saveEditor,addBlock,removeBlock,moveBlock,dropBlock"><i class="mr-1.5 inline-block size-2 rounded-full bg-[#16a34a]"></i>Saved</span>
            <span wire:loading wire:target="saveEditor,addBlock,removeBlock,moveBlock,dropBlock">Saving…</span>
        @endif
    </div>
</header>
