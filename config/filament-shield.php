<?php

declare(strict_types=1);

use App\Lunar\StaffDashboard;
use App\Support\FeatureManifests;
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
/*
 * Read before the framework's facades exist, so FeatureManifests is plain PHP. `config:cache` computes
 * this once at release time; with the cache off it is read on every request.
 */
$features = FeatureManifests::fromDirectory(app_path('Features'));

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
        // Each feature declares the resources Shield manages in its manifest (app/Features, key `staff`).
        'manage' => $features->shieldManagedResources(),
        // Lunar's resources stay closed until a later task audits their writes and opens them.
        'exclude' => LunarPanelManager::getResources(),
    ],

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
            LunarDashboard::class,
            StaffDashboard::class,
            Taxes::class, // Lunar's tax settings cluster, closed with Lunar's resources
            // Each staff page declares `shield_exclude` in its manifest (app/Features). Pages that check
            // their own permission or role are excluded; a page left out of the list gets Shield's `view` permission.
            ...$features->shieldExcludedPages(),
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
