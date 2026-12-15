@php
    $page = request()->route()?->getActionName();
    $isPage = is_string($page) && is_subclass_of($page, \Filament\Pages\Page::class);
    $group = $isPage ? $page::getNavigationGroup() : null;
    $label = $isPage ? $page::getNavigationLabel() : null;
    $trail = $isPage && method_exists($page, 'trail') ? $page::trail(request()->route('contract')) : null;
@endphp

@if ($trail)
<nav aria-label="Breadcrumb" class="su-breadcrumb">
    @if ($trail['url'] !== null)
        <a href="{{ $trail['url'] }}">{{ $trail['label'] }}</a><x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" />
    @endif
    <span class="su-breadcrumb-current">{{ $trail['current'] }}</span>
</nav>
@else

<nav aria-label="Breadcrumb" class="su-breadcrumb">
    <a href="{{ filament()->getHomeUrl() }}">Home</a>
    @if ($label && $label !== 'Dashboard')
        @if (is_string($group) && $group !== '')
            <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span>{{ $group }}</span>
        @endif
        <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span class="su-breadcrumb-current">{{ $label }}</span>
    @else
        <x-filament::icon icon="heroicon-m-chevron-right" aria-hidden="true" /><span class="su-breadcrumb-current">Dashboard</span>
    @endif
</nav>
@endif
