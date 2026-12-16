<?php

use App\Filament\Client\Pages\EmailSettingsPage;
use App\Filament\Staff\Pages\ContractEmailsPage;

/** Which optional emails each contract sends. */
return [
    'staff' => [
        'pages' => [
            // Task 17: checks View:ContractEmailsPage itself (canAccess). It is deliberately not excluded
            // from Shield, so Shield generates that permission.
            ContractEmailsPage::class => ['routes' => ['pages.contract-emails', 'pages.old.contract-emails'], 'shield_exclude' => false],
        ],
    ],
    'client' => [
        'pages' => [
            EmailSettingsPage::class => ['routes' => ['pages.emails']],
        ],
    ],
    'permissions' => [
        'Emails' => [
            'sort' => 60,
            'description' => 'Which optional emails each contract sends. Required emails cannot be switched off.',
            'labels' => [
                'View:ContractEmailsPage' => 'Switch optional emails on or off for a contract',
            ],
        ],
    ],
];
