<?php

use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ComponentPage;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractBuilderList;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractSetup;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Filament\Staff\Pages\FieldGroupList;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Filament\Staff\Pages\RelationshipList;
use App\Filament\Staff\Pages\TemplatesPage;

/** Contract setup: the list, the builder, published versions, delivery addresses and branding. */
return [
    'staff' => [
        'pages' => [
            ContractList::class => ['routes' => ['pages.contracts'], 'shield_exclude' => true],
            NewContractAssistant::class => ['routes' => ['pages.new-contract'], 'shield_exclude' => true],
            ContractBuilder::class => ['routes' => ['pages.contract-builder'], 'shield_exclude' => true],
            ContractBuilderList::class => ['routes' => ['pages.contract-builder-list'], 'shield_exclude' => true],
            ContractBlueprint::class => ['routes' => ['pages.contract-blueprint'], 'shield_exclude' => true],
            TemplatesPage::class => ['routes' => ['pages.contract-templates'], 'shield_exclude' => true],
            FieldGroupList::class => ['routes' => ['pages.field-groups'], 'shield_exclude' => true],
            RelationshipList::class => ['routes' => ['pages.relationships'], 'shield_exclude' => true],
            ComponentPage::class => ['routes' => ['pages.contract-component'], 'shield_exclude' => true],
            ContractSetup::class => ['routes' => ['pages.contract-setup'], 'shield_exclude' => true],
            ContractHub::class => ['routes' => ['pages.contract-hub', 'pages.contract-hub-old'], 'shield_exclude' => true],
            ContractVersionHistory::class => ['routes' => ['pages.contract-versions'], 'shield_exclude' => true],
            AccountsPage::class => ['routes' => ['pages.accounts'], 'shield_exclude' => true],
            AccountAddresses::class => ['routes' => ['pages.delivery-addresses'], 'shield_exclude' => true],
            ContractBrandPage::class => ['routes' => ['pages.contract-branding'], 'shield_exclude' => true],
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
                'Control:FieldGroup' => 'Lock, disable and make optional a contract’s field groups (each change needs a fresh one-time code)',
                'Manage:BlockLibrary' => 'Keep blocks in the block library, and edit them there (blocks are shared by every contract)',
                'Manage:ContractTemplate' => 'Save a contract as a template, and rename, delete and restore templates',
            ],
        ],
    ],
    'action_only' => ['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'ViewAny:ContractVersion', 'Publish:Contract', 'RollBack:Contract', 'Suspend:Contract', 'End:Contract', 'ViewAny:Account', 'Create:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding', 'Manage:BlockLibrary', 'Manage:ContractTemplate', 'Control:FieldGroup'],
];
