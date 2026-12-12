{{-- The bulk order page heading, Figma 29:699: round back button, title and status badges. Escaped output only. --}}
@php($tones = ['warning' => 'su-tone-warning', 'neutral' => 'su-tone-neutral'])
<span class="flex flex-wrap items-center gap-3">
    <a href="{{ $backUrl }}" class="flex size-9 items-center justify-center rounded-lg border border-[#e4e7ec] bg-white text-[#344054]" aria-label="Back to orders" data-test="batch-back">
        <x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />
    </a>
    <span>{{ $title }}</span>
    <span class="su-pill su-tone-violet">Order for several people</span>
    <span class="su-pill {{ $tones[$state['tone']] }}" data-test="batch-state">{{ $state['text'] }}</span>
</span>
