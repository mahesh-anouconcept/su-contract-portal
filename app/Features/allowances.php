<?php

use App\Filament\Client\Pages\MyAllowance;
use App\Filament\Client\Pages\TeamAllowances;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\PeopleAllowances;

/** Uniform allowances: setup, people's balances and requests. */
return [
    'staff' => [
        'pages' => [
            // Task 12A: each allowance page checks its own permission (canAccess).
            AllowanceSetup::class => ['routes' => ['pages.allowances.setup', 'pages.old.allowances-setup'], 'shield_exclude' => true],
            PeopleAllowances::class => ['routes' => ['pages.allowances.people', 'pages.old.allowances-people'], 'shield_exclude' => true],
            AllowanceRequestsPage::class => ['routes' => ['pages.allowances.requests'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            MyAllowance::class => ['routes' => ['pages.my-allowance']],
            TeamAllowances::class => ['routes' => ['pages.team-allowances']],
        ],
    ],
    'permissions' => [
        'Allowances' => [
            'sort' => 50,
            'description' => 'Uniform allowances in client contracts: how many items people get, and changes to one person’s allowance.',
            'labels' => [
                'Update:Contract' => 'Set up allowance groups, rules and resets',
                'Adjust:Allowance' => 'Adjust a person’s allowance, approve requests and cover paid items',
            ],
        ],
    ],
    'action_only' => ['Adjust:Allowance'],
];
