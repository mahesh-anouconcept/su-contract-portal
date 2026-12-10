<?php

use App\Allowances\OrderLines;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Filament\Client\Pages\SpendSummary;
use App\Filament\Client\Pages\TeamOrders;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Orders\PlacedLines;
use App\Orders\SavedOrderLines;

/** Placed orders: approvals, cancelling, order lists and spend reports. */
return [
    'staff' => [
        'pages' => [
            // Checks Approve:Order itself (canAccess).
            OrderApprovalsPage::class => ['routes' => ['pages.order-approvals'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            MyOrders::class => ['routes' => ['pages.orders']],
            TeamOrders::class => ['routes' => ['pages.team-orders']],
            SpendSummary::class => ['routes' => ['pages.spend-summary']],
            OrderApprovalsInbox::class => ['routes' => ['pages.approvals']],
        ],
    ],
    'permissions' => [
        'Orders' => [
            'sort' => 30,
            'description' => 'Orders that wait for Southern Uniforms approval, and cancelling orders.',
            'labels' => [
                'Approve:Order' => 'Approve or reject orders that need Southern Uniforms approval',
                'Cancel:Order' => 'Cancel an order',
            ],
        ],
    ],
    'action_only' => ['Approve:Order', 'Cancel:Order'],
    // Task 13A's saved order lines serve both ports (12A's ledger and 12B's orders).
    'bindings' => [
        OrderLines::class => SavedOrderLines::class,
        PlacedLines::class => SavedOrderLines::class,
    ],
];
