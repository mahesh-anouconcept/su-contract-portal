{{-- Focus mode (Figma 15:777): no sidebar and no top bar, so the builder has the whole screen. --}}
@php($livewire ??= null)
<x-filament-panels::layout.base :livewire="$livewire">
    <div class="fi-layout">
        <div class="fi-main-ctn" style="display: flex; opacity: 1; width: 100%">
            <main class="fi-main" style="max-width: none; width: 100%; padding: 0" id="fi-main-content">
                {{ $slot }}
            </main>
        </div>
    </div>
</x-filament-panels::layout.base>
