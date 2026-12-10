<?php

use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractVersionHistory;

/** Contract setup: the list, the builder, published versions, delivery addresses and branding. */
return [
    'staff' => [
        'pages' => [
            ContractList::class => ['routes' => ['pages.contracts'], 'shield_exclude' => true],
            ContractBuilder::class => ['routes' => ['pages.contract-builder'], 'shield_exclude' => true],
            ContractVersionHistory::class => ['routes' => ['pages.contract-versions'], 'shield_exclude' => true],
            AccountAddresses::class => ['routes' => ['pages.delivery-addresses'], 'shield_exclude' => true],
            ContractBrandPage::class => ['routes' => ['pages.contract-branding'], 'shield_exclude' => true],
        ],
    ],
    'permissions' => [
        'Contracts' => [
            'sort' => 40,
            'description' => 'Each contract’s setup in the contract builder, its published versions, where its orders can be delivered, and how its portal looks.',
            'labels' => [
                'ViewAny:Contract' => 'See contracts and how they are set up',
                'Create:Contract' => 'Create a contract',
                'Update:Contract' => 'Change how a contract is set up',
                'ViewAny:ContractVersion' => 'See contract versions',
                'Publish:Contract' => 'Publish a new contract version',
                'ViewAny:Account' => 'See branch, site and sub-agent delivery addresses',
                'Update:Account' => 'Change delivery addresses and mark sub-agents',
                'ViewAny:ContractBranding' => 'See each contract’s brand',
                'Update:ContractBranding' => 'Change a contract’s logo, colours, name and help contact',
            ],
        ],
    ],
    'action_only' => ['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'ViewAny:ContractVersion', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding'],
];
