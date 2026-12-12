{{-- A product list row's first cell, Figma 17:2 row pattern: 40 px thumbnail, name, SKU in mono. Escaped output only. --}}
@php
    $record = $getRecord();
    $thumb = \App\Filament\Staff\Resources\Products\ProductList::thumbnail($record);
    $count = $record->variants->count();
    $sku = (string) ($record->variants->first()?->sku ?? '');
@endphp
<div class="flex items-center gap-3 px-3 py-2">
    <span class="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-[#eef0f3]">
        @if ($thumb)<img src="{{ $thumb }}" alt="" class="size-full object-cover">@else<x-filament::icon icon="heroicon-o-photo" class="size-4 text-[#98a2b3]" />@endif
    </span>
    <span class="flex min-w-0 flex-col">
        <span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $record->translateAttribute('name') ?? 'Product '.$record->getKey() }}</span>
        <span class="font-mono text-xs leading-4 text-[#667085]">{{ $sku === '' ? 'No variants yet' : $sku.' · '.$count.' '.($count === 1 ? 'variant' : 'variants') }}</span>
    </span>
</div>
