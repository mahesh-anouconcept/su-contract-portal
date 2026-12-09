{{--
    Filament's sign-in card, without Livewire: the staff panel's compiled CSS, colours, font and
    logo (set up by the `panel:lunar` route middleware), and the same simple-page markup.
    Nothing here varies per request, so every bad link gets byte-identical HTML.
--}}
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
    <title>@yield('title') - {{ filament()->getBrandName() }}</title>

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
        <div class="fi-simple-main-ctn">
            <main class="fi-simple-main fi-width-lg">
                <div class="fi-simple-page">
                    <div class="fi-simple-page-content">
                        <x-filament-panels::header.simple :heading="$heading" :subheading="$subheading ?? null" />

                        @yield('content')
                    </div>
                </div>
            </main>
        </div>
    </div>
</body>
</html>
