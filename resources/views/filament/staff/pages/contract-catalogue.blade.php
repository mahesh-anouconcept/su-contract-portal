<x-filament-panels::page>
    {{ $this->form }}

    @if ($this->contract() !== null)
        {{ $this->table }}
    @endif
</x-filament-panels::page>
