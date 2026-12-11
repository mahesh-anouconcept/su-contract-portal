<span class="inline-flex items-center gap-2" data-product-id="{{ $productId }}">
    @if ($imageUrl)
        <img src="{{ $imageUrl }}" alt="" loading="lazy" class="size-8 rounded object-cover">
    @else
        <span data-product-image-placeholder aria-hidden="true" class="inline-flex size-8 items-center justify-center rounded bg-gray-100 text-gray-500 dark:bg-white/10 dark:text-gray-400">
            <x-filament::icon icon="heroicon-o-photo" class="size-4" />
        </span>
    @endif
    <span>{{ $name }}</span>
</span>
