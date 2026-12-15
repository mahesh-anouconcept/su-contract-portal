<div class="flex flex-col gap-2 rounded-lg bg-[#f6f7f9] px-4 py-3 text-sm" data-test="label-preview">
    <p class="flex items-center gap-2"><x-filament::badge color="success" icon="heroicon-m-user-group" size="sm">Clients see</x-filament::badge><span class="text-[#0e1726]">{{ $legal }}</span></p>
    <p class="flex items-center gap-2"><x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Staff see</x-filament::badge><span class="text-[#0e1726]">{{ $label }}</span></p>
    <p class="text-xs leading-4 text-[#667085]">Refused when taken: “Another contract already uses this label. Choose a different one.”</p>
</div>
