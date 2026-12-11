@php
    $variant = $getRecord();
    $page = $getLivewire();
    $row = $page->row($variant->id);
    $price = $row['price'];
    $field = 'price.'.$variant->id;
    $errorId = 'contract-price-error-'.$variant->id;
@endphp

<div class="px-3 py-2">
    @if ($page->canEditPrice($variant->id))
        <div class="max-w-40" wire:key="contract-price-{{ $variant->id }}-{{ $price ?? 'unset' }}">
            <x-filament::input.wrapper prefix="$" :valid="! $errors->has($field)">
                <x-filament::input
                    type="text"
                    inputmode="decimal"
                    maxlength="9"
                    aria-label="Contract price for {{ $variant->sku ?: 'variant '.$variant->id }} in AUD"
                    placeholder="Not set"
                    :aria-invalid="$errors->has($field) ? 'true' : null"
                    :aria-describedby="$errors->has($field) ? $errorId : null"
                    value="{{ $price === null ? '' : \App\Lunar\Staff\Cents::decimal($price) }}"
                    wire:change="stagePrice({{ $variant->id }}, $event.target.value)"
                />
            </x-filament::input.wrapper>
        </div>
    @else
        <span class="text-sm">
            {{ $price === null ? 'Not set' : \App\Lunar\Staff\Cents::format($price) }}
        </span>
    @endif
    @error($field)
        <p id="{{ $errorId }}" class="mt-1 text-xs text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
    @enderror
    @if ($price !== $row['before'])
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
            Was {{ $row['before'] === null ? 'not set' : \App\Lunar\Staff\Cents::format($row['before']) }}
        </p>
    @endif
</div>
