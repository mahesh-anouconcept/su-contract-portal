{{-- The order page heading, Figma 2:9: round back button, "Order #n" and the status badges. Escaped output only. --}}
@php
    $tone = ['gray' => 'neutral', 'primary' => 'info'][$order->state->color()] ?? $order->state->color();
@endphp
<span class="flex flex-wrap items-center gap-3">
    <a href="{{ $backUrl }}" class="flex size-8 items-center justify-center rounded-lg border border-[#d0d5dd] bg-white text-[#344054]" aria-label="Back to orders" data-test="order-back">
        <x-filament::icon icon="heroicon-m-arrow-left" class="size-4" />
    </a>
    <span>{{ $title }}</span>
    <span class="su-pill su-tone-{{ $tone }}" data-test="order-state">{{ $order->state->label() }}</span>
    @if ($order->order_batch_id !== null)<a href="{{ $bulkUrl }}" class="su-pill su-tone-violet" data-test="order-bulk-link">Bulk order</a>@endif
</span>
