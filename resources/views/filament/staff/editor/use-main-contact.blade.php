@if ($email)
    <div class="mt-1">
        <x-filament::button type="button" color="gray" size="sm" wire:click="useMainContact" data-test="use-main-contact">Use main contact: {{ $email }}</x-filament::button>
    </div>
@endif
