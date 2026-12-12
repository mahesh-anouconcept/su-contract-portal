@php($helpEmail = \App\Models\BusinessDetails::query()->value('email'))
@if (filled($helpEmail))
    <a href="mailto:{{ $helpEmail }}" class="su-topbar-icon" title="Help: email Southern Uniforms" aria-label="Help: email Southern Uniforms" data-test="topbar-help">{{ \App\Support\StaffIcon::svg('help') }}</a>
@endif
