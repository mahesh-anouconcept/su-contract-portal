@php
    $onProducts = request()->routeIs('filament.lunar.resources.catalogue-products.index');
    $onOptions = request()->routeIs('filament.lunar.pages.sizes-and-options');
@endphp
@if ($onProducts || $onOptions)
    <nav class="mb-4 flex gap-x-[22px] border-b border-[#e4e7ec] dark:border-white/10" aria-label="Products" data-test="products-tabs">
        @foreach ([['Products', \App\Filament\Staff\Resources\Products\ProductResource::class, $onProducts], ['Sizes and options', \App\Filament\Staff\Pages\ProductOptionsPage::class, $onOptions]] as [$label, $page, $current])
            @if ($page::canAccess())
                <a href="{{ is_subclass_of($page, \Filament\Resources\Resource::class) ? $page::getUrl('index') : $page::getUrl() }}" data-tab="{{ \Illuminate\Support\Str::slug($label) }}" @class([
                    '-mb-px flex h-10 items-center border-b-2 px-0.5 text-[13px] font-medium leading-[18px]',
                    'border-[#242256] text-[#0e1726] dark:text-white' => $current,
                    'border-transparent text-[#475467] hover:text-[#0e1726] dark:text-gray-400' => ! $current,
                ]) @if ($current) aria-current="page" @endif>{{ $label }}</a>
            @endif
        @endforeach
    </nav>
@endif
