<?php

use App\Filament\Client\Pages\RecycleBinPage as ClientRecycleBinPage;
use App\Filament\Staff\Pages\RecycleBinPage;

/** Restoring archived records. */
return [
    'staff' => [
        'pages' => [
            // Gated by `restore.any`, which is never a stored permission.
            RecycleBinPage::class => ['routes' => ['pages.recycle-bin'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            ClientRecycleBinPage::class => ['routes' => ['pages.recycle-bin']],
        ],
    ],
];
