{{-- Column 3 (bottom): keep in the library, and remove from this contract. --}}
@if ($open)
    <div class="mt-4 flex flex-col gap-2" data-test="blueprint-editor-actions">
        @if ($canKeep)
            {{ $this->keepAction }}
        @endif
        @if ($canEdit)
            <button type="button" wire:click="removeBlock" wire:confirm="Remove this block from the contract?" class="rounded-[10px] border border-[#e6e6ee] bg-white px-3.5 py-2 text-sm font-semibold text-[#1d1d2b] hover:bg-[#f6f6f9] dark:text-white" data-test="remove-block">Remove from this contract</button>
        @endif
    </div>
@endif
