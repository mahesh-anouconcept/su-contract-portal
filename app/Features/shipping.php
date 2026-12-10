<?php

use App\Filament\Staff\Pages\DispatchPage;
use App\Shipping\HttpShipStationApi;
use App\Shipping\Ports\ShipStationApi;

/** Task 16A: ShipStation dispatch, shipments and delivered. */
return [
    'staff' => [
        'pages' => [
            // Checks ViewAny:Shipment itself (canAccess), and again on every Livewire request.
            DispatchPage::class => ['routes' => ['pages.dispatch'], 'shield_exclude' => true],
        ],
    ],
    'permissions' => [
        'Shipping' => [
            'sort' => 36,
            'description' => 'Orders sent to ShipStation and the shipments that come back.',
            'labels' => [
                'ViewAny:Shipment' => 'See the dispatch page: orders waiting for ShipStation, failures and shipments that need a person',
                'Resend:Shipment' => 'Send an order to ShipStation again',
            ],
        ],
    ],
    'action_only' => ['ViewAny:Shipment', 'Resend:Shipment'],
    'bindings' => [
        ShipStationApi::class => HttpShipStationApi::class,
    ],
];
