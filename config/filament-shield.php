<?php

declare(strict_types=1);

use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\PeopleAddresses;
use App\Filament\Staff\Pages\PeopleAllowances;
use App\Filament\Staff\Pages\RecycleBinPage;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\Roles\RoleResource;
use App\Filament\Staff\Resources\Staff\StaffResource;
use Filament\Pages\Dashboard;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Lunar\Admin\Filament\Clusters\Taxes;
use Lunar\Admin\Filament\Pages\Dashboard as LunarDashboard;
use Lunar\Admin\LunarPanelManager;
use Lunar\Admin\Models\Staff;

/*
 * Locked down for Task 4A (docs/plans/task-4-roles.md, Revision 1 point 3):
 * - super_admin is a normal role holding every permission: no gate bypass, no panel_user role.
 * - Policies have no restore or force-delete methods; restore goes only through the
 *   step-up-guarded `restore.any` gate.
 * - Lunar's own resources stay out of Shield until each one's writes are audited.
 * - Generated policies are committed; shield:generate, shield:setup, shield:seeder and
 *   shield:super-admin are refused outside tests (LunarPanelServiceProvider).
 */
return [

    'shield_resource' => [
        'slug' => 'roles',
        'show_model_path' => false,
        'cluster' => null,
        'tabs' => [
            'pages' => false,
            'widgets' => false,
            'resources' => true,
            'custom_permissions' => false,
        ],
    ],

    'tenant_model' => null,

    'auth_provider_model' => Staff::class,

    'super_admin' => [
        'enabled' => true,
        'name' => 'super_admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    'panel_user' => [
        'enabled' => false,
        'name' => 'panel_user',
    ],

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        'format_custom_permission_keys' => true,
    ],

    'policies' => [
        'path' => app_path('Policies'),
        // Off: each resource's `manage` list below is its exact set of permissions.
        'merge' => false,
        'generate' => true,
        'methods' => ['viewAny', 'view', 'create', 'update', 'delete'],
        'single_parameter_methods' => ['viewAny', 'create'],
    ],

    'localization' => [
        'enabled' => false,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    'resources' => [
        'subject' => 'model',
        'manage' => [
            // "Update" covers changing roles and deactivating; there is no hard delete of staff.
            StaffResource::class => ['viewAny', 'create', 'update'],
            ProductResource::class => ['viewAny', 'create', 'update', 'delete'],
            RoleResource::class => ['viewAny', 'create', 'update', 'delete'],
        ],
        // Lunar's resources stay closed until a later task audits their writes and opens them.
        'exclude' => LunarPanelManager::getResources(),
    ],

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
            LunarDashboard::class,
            Taxes::class, // Lunar's tax settings cluster, closed with Lunar's resources
            // Task 12C pages check their own named permissions (App\Auth\StaffPermissions, Contracts).
            ContractVersionHistory::class,
            ContractList::class,
            ContractBuilder::class,
            AccountAddresses::class,
            PeopleAddresses::class,
            ContractBrandPage::class,
            // Allowance pages check their own action permissions (Update:Contract, Adjust:Allowance).
            AllowanceSetup::class,
            PeopleAllowances::class,
            AllowanceRequestsPage::class,
            OrderApprovalsPage::class,
            PeopleAddresses::class,
            IntegrationsPage::class, // Task 21: checks the super admin role itself
            ContractCatalogue::class, // checked by its own registry permissions (App\Auth\StaffPermissions::ACTION_ONLY)
            RecycleBinPage::class, // gated by `restore.any`, which is never a stored permission
        ],
    ],

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
            ...LunarPanelManager::getWidgets(), // Lunar's dashboard widgets are removed (LockedDashboard)
        ],
    ],

    'custom_permissions' => [],

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    'register_role_policy' => true,

];
