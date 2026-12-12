{{-- The product editor heading, Figma 18:224: round back button, title with the status pill, then the facts. Escaped output only. --}}
@php
    $tones = ['published' => ['Active', 'text-[#1f7a42]', 'bg-[#2e9e57]'], 'draft' => ['Draft', 'text-[#475467]', 'bg-[#98a2b3]']];
    [$label, $text, $dot] = $tones[$status] ?? $tones['draft'];
@endphp
<span class="-mb-4 -mt-1 flex items-center gap-3">
    <a href="{{ $backUrl }}" class="flex size-[34px] shrink-0 items-center justify-center rounded-lg border border-[#d0d5dd] bg-white text-[#344054] shadow-[0_1px_1px_#1018280d]" aria-label="Back to products" data-test="product-back">
        <x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />
    </a>
    <span class="flex min-w-0 flex-col gap-0.5">
        <span class="flex flex-wrap items-center gap-2.5">
            <span class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726]">{{ $title }}</span>
            <span class="inline-flex items-center gap-1.5 text-xs font-medium leading-4 {{ $text }}" data-test="product-state"><span class="size-1.5 rounded-full {{ $dot }}"></span>{{ $label }}</span>
        </span>
        <span class="text-[13px] font-normal leading-[18px] text-[#475467]" data-test="product-facts">{{ $facts }}</span>
    </span>
</span>
