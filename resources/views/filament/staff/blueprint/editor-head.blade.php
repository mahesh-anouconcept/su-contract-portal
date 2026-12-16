{{-- Column 3 (top): the block editor. A change is saved when a field loses focus and after each add, move or remove. --}}
<div data-test="blueprint-editor">
    @if (! $open)
        <h2 class="mb-1 text-[15px] font-semibold text-[#1d1d2b] dark:text-white">Block editor</h2>
        <p class="text-[13px] text-[#6b6b80]">Open a block in the blueprint to edit it.</p>
    @else
        <div class="mb-3 flex items-center justify-between gap-2">
            <h2 class="flex items-center gap-1.5 text-[15px] font-semibold text-[#1d1d2b] dark:text-white">{{ $name }}
                @if ($description !== '')
                    <span class="inline-flex size-4 cursor-help items-center justify-center rounded-full border border-[#b9b9c9] text-[10px] font-bold text-[#6b6b80]" tabindex="0" role="img" aria-label="{{ $description }}" x-tooltip="{ content: @js($description), theme: $store.theme }">i</span>
                @endif
            </h2>
            <button type="button" wire:click="closeEditor" class="rounded-lg border border-[#e6e6ee] px-2.5 py-1 text-[13px] font-medium text-[#1d1d2b] hover:bg-[#f6f6f9] dark:text-white">Close</button>
        </div>
        <p class="mb-3 flex items-center gap-1.5 text-[13px] text-[#6b6b80]">{{ $ready ? 'Ready-made block' : 'Your block' }}{{ $pending ? ' (not saved yet)' : '' }}
            <span class="inline-flex size-4 cursor-help items-center justify-center rounded-full border border-[#b9b9c9] text-[10px] font-bold text-[#6b6b80]" tabindex="0" role="img" aria-label="A block is saved when you leave a field." x-tooltip="{ content: 'A change is saved when you leave a field, and after you add, move or remove one. A ready-made block is saved once its settings are complete.', theme: $store.theme }">i</span>
        </p>
        @if ($notice !== '')
            <p class="mb-3 rounded-lg border border-[#fecdca] bg-[#fef3f2] px-3 py-2 text-[13px] text-[#b42318]" role="alert" data-test="editor-notice">{{ $notice }}</p>
        @endif
    @endif
</div>
