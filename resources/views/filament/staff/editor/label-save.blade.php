<div class="flex flex-col gap-2" data-test="label-save">
    @if ($error)
        <p class="text-[13px] leading-[18px] text-[#b42323]" role="alert" data-test="label-error">{{ $error }}</p>
    @endif
    @if ($changed)
        <div><x-filament::button type="button" size="sm" wire:click="saveLabel" data-test="save-label">Save label</x-filament::button></div>
    @endif
</div>
