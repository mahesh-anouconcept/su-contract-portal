<?php

/*
 * TEMPORARY (Task S1, plan step 1). Pins what the central lists register today, so moving them into
 * feature manifests (app/Features) cannot change behaviour. Removed in step 7, when the permanent
 * invariant tests replace it. Never add expectations here: a new feature adds a manifest instead.
 */

use App\Allowances\OrderLines;
use App\Auth\StaffPermissions;
use App\Lunar\Http\StaffPanelAccess;
use App\Orders\CheckoutSessions;
use App\Orders\PlacedLines;
use App\Orders\SavedOrderLines;
use App\Payments\CancelsPaymentIntent;
use App\Payments\Ports\PayableOrders;
use App\Payments\SavedPayableOrders;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @return array<string, mixed> */
function pinnedKeySorted(array $map): array
{
    ksort($map);

    return $map;
}

/** @return list<string> */
function pinnedSorted(array $names): array
{
    sort($names);

    return $names;
}

/** @return list<string> */
function pinnedOurs(array $classes): array
{
    $ours = array_values(array_filter($classes, fn (string $class): bool => str_starts_with($class, 'App\\')));
    sort($ours);

    return $ours;
}

it('registers exactly today\'s staff pages and resources on the staff panel', function () {
    $panel = Filament::getPanel('lunar');

    expect(pinnedOurs($panel->getPages()))->toBe([
        'App\Filament\Staff\Pages\AccountAddresses',
        'App\Filament\Staff\Pages\AllowanceRequestsPage',
        'App\Filament\Staff\Pages\AllowanceSetup',
        'App\Filament\Staff\Pages\ContractBrandPage',
        'App\Filament\Staff\Pages\ContractBuilder',
        'App\Filament\Staff\Pages\ContractCatalogue',
        'App\Filament\Staff\Pages\ContractEmailsPage',
        'App\Filament\Staff\Pages\ContractList',
        'App\Filament\Staff\Pages\ContractVersionHistory',
        'App\Filament\Staff\Pages\IntegrationsPage',
        'App\Filament\Staff\Pages\OrderApprovalsPage',
        'App\Filament\Staff\Pages\PeopleAddresses',
        'App\Filament\Staff\Pages\PeopleAllowances',
        'App\Filament\Staff\Pages\RecycleBinPage',
    ])->and(pinnedOurs($panel->getResources()))->toBe([
        'App\Filament\Staff\Resources\Products\ProductResource',
        'App\Filament\Staff\Resources\Roles\RoleResource',
        'App\Filament\Staff\Resources\Staff\StaffResource',
    ]);
});

it('registers exactly today\'s client pages and resources on the client panel', function () {
    $panel = Filament::getPanel('portal');

    expect(pinnedOurs($panel->getPages()))->toBe([
        'App\Filament\Client\Pages\AcceptTerms',
        'App\Filament\Client\Pages\BulkOrder',
        'App\Filament\Client\Pages\CartPage',
        'App\Filament\Client\Pages\CheckoutPage',
        'App\Filament\Client\Pages\EmailSettingsPage',
        'App\Filament\Client\Pages\MyAllowance',
        'App\Filament\Client\Pages\MyDetails',
        'App\Filament\Client\Pages\MyOrders',
        'App\Filament\Client\Pages\OrderApprovalsInbox',
        'App\Filament\Client\Pages\OrderConfirmationPage',
        'App\Filament\Client\Pages\PrivacyNotice',
        'App\Filament\Client\Pages\ProductPage',
        'App\Filament\Client\Pages\RecycleBinPage',
        'App\Filament\Client\Pages\Shop',
        'App\Filament\Client\Pages\SpendSummary',
        'App\Filament\Client\Pages\TeamAllowances',
        'App\Filament\Client\Pages\TeamOrders',
    ])->and(pinnedOurs($panel->getResources()))->toBe([
        'App\Filament\Client\Resources\People\PeopleResource',
        'App\Filament\Client\Resources\Roles\ClientRoleResource',
    ]);
});

it('lets a super admin with MFA through the staff access middleware on exactly today\'s routes', function () {
    $staff = superAdmin();
    $this->actingAs($staff, 'staff');
    $prefix = 'filament.lunar.';
    $allowed = [];

    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, $prefix)) {
            continue;
        }

        $request = Request::create('/');
        $request->setRouteResolver(fn () => $route);
        $request->setLaravelSession(app('session')->driver());

        try {
            app(StaffPanelAccess::class)->handle($request, fn () => response('through'));
            $allowed[] = substr($name, strlen($prefix));
        } catch (HttpException $refused) {
            expect($refused->getStatusCode())->toBe(403);
        }
    }

    sort($allowed);

    expect($allowed)->toBe([
        'auth.logout',
        'auth.multi-factor-authentication.set-up-required',
        'pages.allowances.people',
        'pages.allowances.requests',
        'pages.allowances.setup',
        'pages.contract-branding',
        'pages.contract-builder',
        'pages.contract-catalogue',
        'pages.contract-emails',
        'pages.contract-versions',
        'pages.contracts',
        'pages.dashboard',
        'pages.delivery-addresses',
        'pages.integrations',
        'pages.order-approvals',
        'pages.people-addresses',
        'pages.recycle-bin',
        'resources.catalogue-products.create',
        'resources.catalogue-products.edit',
        'resources.catalogue-products.index',
        'resources.roles.create',
        'resources.roles.edit',
        'resources.roles.index',
        'resources.staff.index',
    ]);
});

it('keeps today\'s staff permission areas, their order, labels and action-only names', function () {
    $areas = StaffPermissions::areas();

    expect(array_keys($areas))->toBe(['Staff', 'Client people', 'Orders', 'Contracts', 'Allowances', 'Emails', 'Catalogue', 'Contract catalogue', 'Roles'])
        ->and(md5(json_encode($areas, JSON_UNESCAPED_UNICODE)))->toBe('f40b83b20def4b82c47132f7cca1607f')
        ->and(StaffPermissions::names())->toBe(['ViewAny:Staff', 'Create:Staff', 'Update:Staff', 'Create:Membership', 'ViewAny:PersonAddress', 'Update:PersonAddress', 'Approve:Order', 'Cancel:Order', 'ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'ViewAny:ContractVersion', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding', 'Adjust:Allowance', 'View:ContractEmailsPage', 'ViewAny:Product', 'Create:Product', 'Update:Product', 'Delete:Product', 'ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:ProductStock', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:Role', 'Create:Role', 'Update:Role', 'Delete:Role'])
        ->and(pinnedSorted(StaffPermissions::actionOnly()))->toBe(pinnedSorted(['Create:Membership', 'ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Adjust:Allowance', 'ViewAny:ContractVersion', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding', 'ViewAny:PersonAddress', 'Update:PersonAddress', 'Approve:Order', 'Cancel:Order', 'ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:ProductStock', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice']));
});

it('keeps today\'s Shield page exclusions and managed resources', function () {
    $excluded = array_values(array_unique(config('filament-shield.pages.exclude')));
    sort($excluded);

    expect($excluded)->toBe([
        'App\Filament\Staff\Pages\AccountAddresses',
        'App\Filament\Staff\Pages\AllowanceRequestsPage',
        'App\Filament\Staff\Pages\AllowanceSetup',
        'App\Filament\Staff\Pages\ContractBrandPage',
        'App\Filament\Staff\Pages\ContractBuilder',
        'App\Filament\Staff\Pages\ContractCatalogue',
        'App\Filament\Staff\Pages\ContractList',
        'App\Filament\Staff\Pages\ContractVersionHistory',
        'App\Filament\Staff\Pages\IntegrationsPage',
        'App\Filament\Staff\Pages\OrderApprovalsPage',
        'App\Filament\Staff\Pages\PeopleAddresses',
        'App\Filament\Staff\Pages\PeopleAllowances',
        'App\Filament\Staff\Pages\RecycleBinPage',
        'Filament\Pages\Dashboard',
        'Lunar\Admin\Filament\Clusters\Taxes',
        'Lunar\Admin\Filament\Pages\Dashboard',
    ])->and(pinnedKeySorted(config('filament-shield.resources.manage')))->toBe(pinnedKeySorted([
        'App\Filament\Staff\Resources\Staff\StaffResource' => ['viewAny', 'create', 'update'],
        'App\Filament\Staff\Resources\Products\ProductResource' => ['viewAny', 'create', 'update', 'delete'],
        'App\Filament\Staff\Resources\Roles\RoleResource' => ['viewAny', 'create', 'update', 'delete'],
    ]))->and(config('filament-shield.pages.exclude'))->not->toContain('App\Filament\Staff\Pages\ContractEmailsPage');
});

it('keeps today\'s port bindings', function () {
    expect(app(OrderLines::class))->toBeInstanceOf(SavedOrderLines::class)
        ->and(app(PlacedLines::class))->toBeInstanceOf(SavedOrderLines::class)
        ->and(app(CheckoutSessions::class))->toBeInstanceOf(CancelsPaymentIntent::class)
        ->and(app(PayableOrders::class))->toBeInstanceOf(SavedPayableOrders::class);
});
