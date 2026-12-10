<?php

use App\Filament\Staff\Pages\IntegrationsPage;

/** Integration keys, set by the super admin. */
return [
    'staff' => [
        'pages' => [
            // Task 21: checks the super admin role itself (canAccess).
            IntegrationsPage::class => ['routes' => ['pages.integrations'], 'shield_exclude' => true],
        ],
    ],
];
