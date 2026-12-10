<?php

use App\Filament\Staff\Resources\Roles\RoleResource;

/** The roles staff can hold. */
return [
    'staff' => [
        'resources' => [
            RoleResource::class => [
                'routes' => ['resources.roles.index', 'resources.roles.create', 'resources.roles.edit'],
                'shield_manage' => ['viewAny', 'create', 'update', 'delete'],
            ],
        ],
    ],
    'permissions' => [
        'Roles' => [
            'sort' => 90,
            'description' => 'The roles staff can hold, and what each role allows.',
            'labels' => [
                'ViewAny:Role' => 'See roles',
                'Create:Role' => 'Create roles',
                'Update:Role' => 'Edit roles',
                'Delete:Role' => 'Delete roles',
            ],
        ],
    ],
];
