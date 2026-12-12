{{--
    Filament's sign-in card, without Livewire: the panel's compiled CSS, colours, font and logo
    (set up by the panel's route middleware), and the same simple-page markup. Staff pages are one
    card under the Southern Uniforms brand (Figma 26:8). Client pages are the brand panel beside the
    form (Figma 27:66); the brand is the contract of a link whose signature was checked, and
    Southern Uniforms for a link that is bad or unsigned, so a bad link says nothing about any contract.
    Nothing varies by the visitor's input, so every bad link gets byte-identical HTML.
--}}
@php
    $isClient = filament()->getId() === \App\Auth\PanelAccess::CLIENT_PANEL;
    $context = app(\App\Support\ContractContext::class);
    $contract = $isClient && $context->has() ? $context->contract() : null;
    if ($contract !== null) {
        app(\App\Branding\ClientTheme::class)->apply($contract); // the contract's colour on the buttons, as on the sign-in page
    }
    $brand = \App\Branding\ContractBrand::for($contract);
    $logoUrl = $contract !== null && $brand->logoPath !== null ? app(\App\Branding\SignInBrand::class)->logoUrl($contract) : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="fi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    @if ($favicon = filament()->getFavicon())
        <link rel="icon" href="{{ $favicon }}">
    @endif
    <title>@yield('title') - {{ $isClient ? $brand->name : filament()->getBrandName() }}</title>

    @filamentStyles
    {{ filament()->getTheme()->getHtml() }}
    {{ filament()->getFontHtml() }}

    <style>
        :root { --font-family: '{{ filament()->getFontFamily() }}'; }
        .su-field { display: grid; gap: .5rem; }
        .su-form { display: grid; gap: 1.5rem; }
    </style>
</head>
<body class="fi-body fi-panel-{{ filament()->getId() }}">
    <div class="fi-simple-layout">
        @if ($isClient)
            @include('filament.auth.brand-panel', ['brand' => $brand, 'logoUrl' => $logoUrl])
        @else
            @include('filament.staff.auth-brand')
        @endif

        <div class="fi-simple-main-ctn">
            <main class="fi-simple-main fi-width-lg">
                <div class="fi-simple-page">
                    <div class="fi-simple-page-content">
                        @hasSection('eyebrow')
                            <p class="su-invite-eyebrow">@yield('eyebrow')</p>
                        @endif
                        @hasSection('icon')
                            <span class="su-auth-icon {{ ($iconTone ?? null) === 'warn' ? 'su-auth-icon-warn' : '' }}" aria-hidden="true">@yield('icon')</span>
                        @endif

                        <x-filament-panels::header.simple :heading="$heading" :subheading="$subheading ?? null" />

                        @yield('content')
                    </div>
                </div>
            </main>
        </div>
    </div>
</body>
</html>
