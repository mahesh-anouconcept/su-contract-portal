{{-- A block card's badges, Figma B-01: Required, On publish, Saved or Not saved. --}}
<div class="flex shrink-0 items-center gap-2" data-test="block-badges">
    @if ($required)
        <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Required</x-filament::badge>
    @endif
    <x-filament::badge color="primary" icon="heroicon-m-square-3-stack-3d" size="sm">On publish</x-filament::badge>
    @if (($status['state'] ?? null) === 'not_saved' || ($status['state'] ?? null) === 'conflict')
        <x-filament::badge color="danger" icon="heroicon-m-exclamation-triangle" size="sm" data-test="badge-not-saved">Not saved</x-filament::badge>
    @elseif ($stored)
        <x-filament::badge color="gray" icon="heroicon-m-check-circle" size="sm" data-test="badge-saved">Saved</x-filament::badge>
    @else
        <x-filament::badge color="gray" size="sm" data-test="badge-default">Default</x-filament::badge>
    @endif
</div>
