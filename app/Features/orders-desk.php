<?php

use App\Filament\Staff\Pages\OrderBatchRecord;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\PersonRecord;
use App\Filament\Staff\Pages\StaffContractAccessPage;

/** Task 11A: the orders desk, the people directory and which contracts each staff member sees. */
return [
    'staff' => [
        'pages' => [
            // Each page checks its own permission (canAccess) and asks again on every Livewire request.
            OrdersDesk::class => ['routes' => ['pages.order-desk'], 'shield_exclude' => true],
            OrderDeskRecord::class => ['routes' => ['pages.order-desk-record', 'pages.old.order-desk-order'], 'shield_exclude' => true],
            OrderBatchRecord::class => ['routes' => ['pages.order-batch-record', 'pages.old.order-desk-bulk'], 'shield_exclude' => true],
            OrderPackingSlip::class => ['routes' => ['pages.order-packing-slip', 'pages.order-packing-slip-batch', 'pages.old.order-desk-packing-slip'], 'shield_exclude' => true],
            PeopleDirectory::class => ['routes' => ['pages.people-directory'], 'shield_exclude' => true],
            PersonRecord::class => ['routes' => ['pages.person-record', 'pages.old.people-directory-person'], 'shield_exclude' => true],
            // Super admin only: canAccess() requires the role and Update:StaffContractAccess.
            StaffContractAccessPage::class => ['routes' => ['pages.staff-contract-access'], 'shield_exclude' => true],
        ],
    ],
    'permissions' => [
        'Orders desk and people' => [
            'sort' => 35,
            'description' => 'Orders and people across the contracts a staff member may see, refunds, exports, and which contracts each person sees.',
            'labels' => [
                'ViewAny:OrderDetail' => 'See the orders desk and orders in the contracts you may see',
                'Export:OrderDetail' => 'Export orders to a CSV file',
                'Refund:Order' => 'Refund a card-paid item on an order',
                'Comment:Order' => 'Post a comment on an order that the person and their admins can read',
                'CommentClientAdmins:Order' => 'Post a comment on an order that only the client\'s admins can read',
                'CommentInternal:Order' => 'Post an internal comment on an order (Southern Uniforms only)',
                'ViewAny:Membership' => 'See the people directory',
                'Update:StaffContractAccess' => 'Choose which contracts staff may see (super admin only)',
            ],
        ],
    ],
    'action_only' => ['ViewAny:OrderDetail', 'Export:OrderDetail', 'Refund:Order', 'Comment:Order', 'CommentClientAdmins:Order', 'CommentInternal:Order', 'ViewAny:Membership', 'Update:StaffContractAccess'],
];
