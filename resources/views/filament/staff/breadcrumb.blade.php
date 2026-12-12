@php
    $page = request()->route()?->getActionName();
    $isPage = is_string($page) && is_subclass_of($page, \Filament\Pages\Page::class);
    $group = $isPage ? $page::getNavigationGroup() : null;
    $label = $isPage ? $page::getNavigationLabel() : null;
@endphp

<nav aria-label="Breadcrumb" class="su-breadcrumb">
    <a href="{{ filament()->getUrl() }}">Home</a>
    @if ($label && $label !== 'Dashboard')
        @if (is_string($group) && $group !== '')
            <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span>{{ $group }}</span>
        @endif
        <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span class="su-breadcrumb-current">{{ $label }}</span>
    @else
        <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span class="su-breadcrumb-current">Dashboard</span>
    @endif
</nav>
