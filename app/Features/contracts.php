<?php

use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractSetup;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Filament\Staff\Pages\NewContract;

/** Contract setup: the list, the builder, published versions, delivery addresses and branding. */
return [
    'staff' => [
        'pages' => [
            ContractList::class => ['routes' => ['pages.contracts'], 'shield_exclude' => true],
            NewContract::class => ['routes' => ['pages.contract-new'], 'shield_exclude' => true],
            ContractBuilder::class => ['routes' => ['pages.contract-builder'], 'shield_exclude' => true],
            ContractEditor::class => ['routes' => ['pages.contract-editor'], 'shield_exclude' => true],
            ContractSetup::class => ['routes' => ['pages.contract-setup'], 'shield_exclude' => true],
            ContractHub::class => ['routes' => ['pages.contract-hub', 'pages.contract-hub-old', 'pages.contract-hub-bare'], 'shield_exclude' => true],
            ContractVersionHistory::class => ['routes' => ['pages.contract-versions', 'pages.old.contract-versions'], 'shield_exclude' => true],
            AccountsPage::class => ['routes' => ['pages.accounts', 'pages.old.accounts'], 'shield_exclude' => true],
            AccountAddresses::class => ['routes' => ['pages.delivery-addresses', 'pages.old.delivery-addresses'], 'shield_exclude' => true],
            ContractBrandPage::class => ['routes' => ['pages.contract-branding', 'pages.old.contract-branding'], 'shield_exclude' => true],
        ],
    ],
    'permissions' => [
        'Contracts' => [
            'sort' => 40,
            'description' => 'Each contract’s setup in the contract builder, its published versions, its branches and where its orders can be delivered, and how its portal looks.',
            'labels' => [
                'ViewAny:Contract' => 'See contracts and how they are set up',
                'Create:Contract' => 'Create a contract',
                'Update:Contract' => 'Change how a contract is set up',
                'ViewAny:ContractVersion' => 'See contract versions',
                'Publish:Contract' => 'Publish a new contract version',
                'RollBack:Contract' => 'Roll a contract back to an older version (publishes a copy as a new version)',
                'Suspend:Contract' => 'Pause ordering for a contract, and resume it',
                'End:Contract' => 'End a contract now, or end it earlier by date, and reopen one that staff ended (each needs a fresh one-time code)',
                'ViewAny:Account' => 'See branch, site and sub-agent delivery addresses',
                'Create:Account' => 'Add branches under a contract’s head office',
                'Update:Account' => 'Rename, move and deactivate branches, change delivery addresses and mark sub-agents',
                'ViewAny:ContractBranding' => 'See each contract’s brand',
                'Update:ContractBranding' => 'Change a contract’s logo, colours, name and help contact',
            ],
        ],
    ],
    'action_only' => ['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'ViewAny:ContractVersion', 'Publish:Contract', 'RollBack:Contract', 'Suspend:Contract', 'End:Contract', 'ViewAny:Account', 'Create:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding'],
];
