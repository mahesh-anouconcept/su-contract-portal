<?php

use App\Filament\Staff\Pages\SettingsHub;

/** Redesign R2b: Settings, the one page that links to every page the sidebar no longer lists. */
return [
    'staff' => [
        'pages' => [
            // Opens only when a card would show; each card is gated by the page it links to.
            SettingsHub::class => ['routes' => ['pages.settings'], 'shield_exclude' => true],
        ],
    ],
];
