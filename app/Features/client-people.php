<?php

use App\Filament\Client\Pages\MyDetails;
use App\Filament\Client\Resources\People\PeopleResource;
use App\Filament\Client\Resources\Roles\ClientRoleResource;
use App\Filament\Staff\Pages\ActingSessionRecord;
use App\Filament\Staff\Pages\PeopleAddresses;

/** People in client contracts: who signs in, their roles and their delivery addresses. */
return [
    'staff' => [
        'pages' => [
            PeopleAddresses::class => ['routes' => ['pages.people-addresses', 'pages.old.people-addresses'], 'shield_exclude' => true],
            ActingSessionRecord::class => ['routes' => ['pages.acting-session-record', 'pages.old.people-directory-acting-session'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            MyDetails::class => ['routes' => ['pages.my-details']],
        ],
        'resources' => [
            PeopleResource::class => ['routes' => ['resources.people.index']],
            ClientRoleResource::class => ['routes' => ['resources.roles.index']],
        ],
    ],
    'permissions' => [
        'Client people' => [
            'sort' => 20,
            'description' => 'People in client contracts: who can sign in to each contract’s portal.',
            'labels' => [
                'Create:Membership' => 'Invite a contract’s main client admin',
                'ViewAny:PersonAddress' => 'See people’s delivery addresses',
                'Update:PersonAddress' => 'Add and change people’s delivery addresses',
                'Leave:Membership' => 'Mark a person as a leaver, and undo it',
                'Erase:Membership' => 'Remove a leaver’s personal data now (needs a fresh code)',
                'ActOnBehalf:Membership' => 'Sign in as a client person to act for them (each start needs a fresh code and a reason)',
            ],
        ],
    ],
    'action_only' => ['Create:Membership', 'ViewAny:PersonAddress', 'Update:PersonAddress', 'Leave:Membership', 'Erase:Membership', 'ActOnBehalf:Membership'],
];
