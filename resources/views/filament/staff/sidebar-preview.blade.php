@php($previews = \App\Filament\Staff\Navigation\SidebarExtras::previews())
@if ($previews !== [])
    <div class="su-preview" x-data="{ open: false }" x-on:keydown.escape.window="open = false" data-test="sidebar-preview">
        <div x-show="open" x-cloak x-transition.opacity class="su-preview-list" role="menu">
            @foreach ($previews as $preview)
                <a href="{{ $preview['url'] }}" target="_blank" rel="noopener" role="menuitem" class="su-pin"><span class="su-pin-dot" style="background-color: {{ $preview['colour'] }}" aria-hidden="true"></span>{{ $preview['name'] }}</a>
            @endforeach
        </div>
        <button type="button" class="su-preview-card" x-on:click="open = ! open" x-bind:aria-expanded="open">
            {{ \App\Support\StaffIcon::svg('eye') }}
            <span class="min-w-0 flex-1 text-left">
                <span class="su-preview-title">Preview a client portal</span>
                <span class="su-preview-sub">See it as their staff do</span>
            </span>
            {{ \App\Support\StaffIcon::svg('chevron-right', 16) }}
        </button>
    </div>
@endif
