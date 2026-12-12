@php($pins = \App\Filament\Staff\Navigation\SidebarExtras::pins())
@if ($pins !== [])
    <div class="su-nav-group" data-test="sidebar-pins">
        <p class="su-nav-heading">Pinned contracts</p>
        <ul>
            @foreach ($pins as $pin)
                <li><a href="{{ $pin['url'] }}" class="su-pin"><span class="su-pin-dot" style="background-color: {{ $pin['colour'] }}" aria-hidden="true"></span>{{ $pin['name'] }}</a></li>
            @endforeach
        </ul>
    </div>
@endif
