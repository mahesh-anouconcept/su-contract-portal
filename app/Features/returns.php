<?php

use App\Filament\Client\Pages\Returns;
use App\Filament\Client\Pages\ReturnSlip;
use App\Filament\Staff\Pages\ReturnRecord;
use App\Filament\Staff\Pages\ReturnsDesk;

/** Task 16B-1: returns (request, approve, receive, complete) for client people and Southern Uniforms staff. */
return [
    'staff' => [
        'pages' => [
            // Each page checks its own permission (canAccess) and asks again on every Livewire request.
            ReturnsDesk::class => ['routes' => ['pages.returns-desk'], 'shield_exclude' => true],
            ReturnRecord::class => ['routes' => ['pages.return-record', 'pages.old.returns-desk-return'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            Returns::class => ['routes' => ['pages.returns']],
            ReturnSlip::class => ['routes' => ['pages.returns.slip']],
        ],
    ],
    'permissions' => [
        'Returns' => [
            'sort' => 37,
            'description' => 'Returns: see them, ask for one for a client, approve or reject, and receive and finish them (refunds and allowance).',
            'labels' => [
                'ViewAny:OrderReturn' => 'See returns in the contracts you may see',
                'Create:OrderReturn' => 'Ask for a return on a client’s order (including a faulty item after the window)',
                'Approve:OrderReturn' => 'Approve or reject a return, and finish it once received (refunds and allowance)',
                'Receive:OrderReturn' => 'Record the items of a return as received, with their condition',
            ],
        ],
    ],
    'action_only' => ['ViewAny:OrderReturn', 'Create:OrderReturn', 'Approve:OrderReturn', 'Receive:OrderReturn'],
];
