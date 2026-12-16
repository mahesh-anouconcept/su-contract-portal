<?php

use App\Filament\Staff\Pages\ContractCatalogue;

/** Which products each contract sells, and at what price. */
return [
    'staff' => [
        'pages' => [
            // Checked by its own registry permissions (action-only below).
            ContractCatalogue::class => ['routes' => ['pages.contract-catalogue', 'pages.old.contract-catalogue'], 'shield_exclude' => true],
        ],
    ],
    'permissions' => [
        'Contract catalogue' => [
            'sort' => 80,
            'description' => 'Manage the variants a contract sells and its AUD price list.',
            'labels' => [
                'ViewAny:ContractCatalogue' => 'Open and export a contract’s catalogue',
                'Update:ContractProduct' => 'Choose the products and variants a contract sells',
                'Update:ContractPrice' => 'Edit and import a contract’s prices',
            ],
        ],
    ],
    'action_only' => ['ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice'],
];
