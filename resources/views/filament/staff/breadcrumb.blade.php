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
            <span aria-hidden="true">/</span><span>{{ $group }}</span>
        @endif
        <span aria-hidden="true">/</span><span class="su-breadcrumb-current">{{ $label }}</span>
    @else
        <span aria-hidden="true">/</span><span class="su-breadcrumb-current">Dashboard</span>
    @endif
</nav>
