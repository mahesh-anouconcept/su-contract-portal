{{--
    The brand panel beside the client sign-in and password pages (Figma 27:205). $brand is the
    contract's brand, but only when the visitor came through its signed address (SignInBrand);
    everyone else gets the Southern Uniforms brand. Colours are strict #RRGGBB (ContractBrand).
--}}
@php
    $initials = collect(preg_split('/\s+/', trim($brand->name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $help = $brand->helpPhone ?? $brand->helpEmail;
@endphp
<aside class="su-split-brand {{ $brand->isLight() ? 'su-split-brand-light' : '' }}" style="--su-split-bg: {{ $brand->primary }}" data-test="auth-brand-panel">
    <div class="su-split-brand-top">
        <span class="su-split-mark" aria-hidden="true">
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="">
            @else
                {{ $initials }}
            @endif
        </span>
        <span>
            <span class="su-split-name">{{ $brand->name }}</span>
            <span class="su-split-sub">Uniform portal</span>
        </span>
    </div>
    <div class="su-split-welcome">
        <h2>{{ $brand->welcomeHeading ?? ($brand->isCustom ? 'Uniforms for the '.$brand->name.' team' : 'Welcome to your uniform portal') }}</h2>
        <p>{{ $brand->welcomeMessage ?? 'Order your staff uniform, see your allowance and track deliveries.' }}</p>
        <ul>
            @foreach (['Order within your allowance', 'Track every order to your door', 'Approvals in one place'] as $point)
                <li><x-filament::icon icon="heroicon-o-check-circle" class="su-split-tick" aria-hidden="true" />{{ $point }}</li>
            @endforeach
        </ul>
    </div>
    <p class="su-split-foot">Run by Southern Uniforms{{ $brand->isCustom ? ' for '.$brand->name : '' }}{{ $help ? ' · Help: '.$help : '' }}</p>
</aside>
