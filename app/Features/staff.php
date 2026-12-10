<?php

use App\Filament\Staff\Resources\Staff\StaffResource;

/** Southern Uniforms staff accounts. */
return [
    'staff' => [
        'resources' => [
            StaffResource::class => [
                'routes' => ['resources.staff.index'],
                // "Update" covers changing roles and deactivating; there is no hard delete of staff.
                'shield_manage' => ['viewAny', 'create', 'update'],
            ],
        ],
    ],
    'permissions' => [
        'Staff' => [
            'sort' => 10,
            'description' => 'Southern Uniforms staff accounts, their roles and their sign-in access.',
            'labels' => [
                'ViewAny:Staff' => 'See the staff list',
                'Create:Staff' => 'Invite staff and resend invitations',
                'Update:Staff' => 'Change staff roles, deactivate and reactivate staff',
            ],
        ],
    ],
];
