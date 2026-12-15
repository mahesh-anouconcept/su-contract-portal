<?php

use App\Lunar\Http\StaffPanelAccess;
use App\Models\Role;
use App\Support\FeatureManifests;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

const STAFF_PREFIX = 'filament.lunar.';

/** @return array<string, LaravelRoute> staff panel routes behind the staff access middleware, by name after the prefix */
function guardedStaffRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();

        if (str_starts_with($name, STAFF_PREFIX) && in_array(StaffPanelAccess::class, $route->gatherMiddleware(), true)) {
            $routes[substr($name, strlen(STAFF_PREFIX))] = $route;
        }
    }

    return $routes;
}

/** @return list<string> the routes that stay outside the manifests: the dashboard and the pre-MFA routes */
function centralStaffRoutes(): array
{
    return ['pages.dashboard', 'auth.multi-factor-authentication.set-up-required', 'auth.logout'];
}

/** The address of a guarded route, filling a record parameter with a real record. */
function staffRouteUrl(string $name): string
{
    $records = [
        'resources.roles.edit' => fn () => Role::query()->value('id'),
        'resources.catalogue-products.edit' => fn () => builderProduct(),
        'pages.contract-builder' => fn () => contractWithVersion()->slug,
        'pages.contract-editor' => fn () => contractWithVersion()->slug,
        'pages.contract-setup' => fn () => contractWithVersion()->slug,
        'pages.contract-hub' => fn () => contractWithVersion()->slug,
        'pages.contract-hub-old' => fn () => contractWithVersion()->slug,
        'pages.contract-hub-bare' => fn () => contractWithVersion()->slug,
        'pages.accounts' => fn () => contractWithVersion()->slug,
        'pages.people-addresses' => fn () => contractWithVersion()->slug,
        'pages.delivery-addresses' => fn () => contractWithVersion()->slug,
        'pages.allowances.setup' => fn () => contractWithVersion()->slug,
        'pages.allowances.people' => fn () => contractWithVersion()->slug,
        'pages.contract-versions' => fn () => contractWithVersion()->slug,
        'pages.contract-catalogue' => fn () => contractWithVersion()->slug,
        'pages.contract-emails' => fn () => contractWithVersion()->slug,
        'pages.contract-branding' => fn () => contractWithVersion()->slug,
    ];

    $route = guardedStaffRoutes()[$name];
    $parameters = array_fill_keys($route->parameterNames(), null);

    foreach ($parameters as $parameter => $unused) {
        expect(array_key_exists($name, $records))->toBeTrue("$name has the parameter $parameter: tell this test where to find a record");
        $parameters[$parameter] = $records[$name]();
    }

    return route(STAFF_PREFIX.$name, $parameters);
}

it('resolves every declared staff route to the page or resource it is declared under', function () {
    $manifests = app(FeatureManifests::class);
    $routes = guardedStaffRoutes();

    foreach ($manifests->staffPages() as $page => $entry) {
        foreach ($entry['routes'] as $name) {
            expect(array_key_exists($name, $routes))->toBeTrue("$page declares $name, which is not a staff route")
                ->and($routes[$name]->getActionName())->toBe($page);
        }
    }

    foreach ($manifests->staffResources() as $resource => $entry) {
        foreach ($entry['routes'] as $name) {
            expect(array_key_exists($name, $routes))->toBeTrue("$resource declares $name, which is not a staff route")
                ->and($routes[$name]->getActionName())->toStartWith(substr($resource, 0, strrpos($resource, '\\') + 1));
        }
    }
});

it('declares every staff page and resource route that the application serves from App\Filament\Staff', function () {
    $declared = [...app(FeatureManifests::class)->staffRoutes(), ...centralStaffRoutes()];

    foreach (guardedStaffRoutes() as $name => $route) {
        if (str_starts_with($route->getActionName(), 'App\\Filament\\Staff\\')) {
            expect($declared)->toContain($name);
        }
    }
});

it('lets a super admin with MFA through the staff access middleware on every declared route', function () {
    $this->actingAs(superAdmin(), 'staff');

    foreach ([...app(FeatureManifests::class)->staffRoutes(), ...centralStaffRoutes()] as $name) {
        $request = Request::create('/');
        $request->setRouteResolver(fn () => guardedStaffRoutes()[$name]);
        $request->setLaravelSession(app('session')->driver());

        expect(app(StaffPanelAccess::class)->handle($request, fn () => response('through'))->getContent())->toBe('through');
    }
});

it('refuses a super admin with MFA on every staff route that no manifest declares, Lunar\'s own included', function () {
    $this->actingAs(superAdmin(), 'staff');
    $declared = [...app(FeatureManifests::class)->staffRoutes(), ...centralStaffRoutes()];
    $undeclared = array_diff(array_keys(guardedStaffRoutes()), $declared);

    expect($undeclared)->not->toBeEmpty();

    foreach ($undeclared as $name) {
        $route = guardedStaffRoutes()[$name];
        $request = Request::create('/');
        $request->setRouteResolver(fn () => $route);
        $request->setLaravelSession(app('session')->driver());

        try {
            app(StaffPanelAccess::class)->handle($request, fn () => response('through'));
            $status = 200;
        } catch (HttpException $refused) {
            $status = $refused->getStatusCode();
        }

        expect($status)->toBe(403, "The undeclared route $name was not refused");
    }

    $this->get('/admin/products')->assertForbidden();
    $this->get('/admin/taxes')->assertForbidden();
});

it('refuses a staff member with no permissions on every declared staff page and resource', function () {
    $this->actingAs(staffMember(), 'staff');

    foreach (app(FeatureManifests::class)->staffRoutes() as $name) {
        $this->get(staffRouteUrl($name))->assertForbidden();
    }
});

it('refuses a manifest that declares a Lunar route under one of our pages', function () {
    $this->actingAs(superAdmin(), 'staff');
    $directory = sys_get_temp_dir().'/feature-manifests-'.bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents("$directory/a.php", "<?php return ['staff' => ['pages' => ['App\\\\Filament\\\\Staff\\\\Pages\\\\ContractList' => ['routes' => ['resources.products.index'], 'shield_exclude' => true]]]];");
    $manifests = FeatureManifests::fromDirectory($directory);
    unlink("$directory/a.php");
    rmdir($directory);

    $route = guardedStaffRoutes()['resources.products.index'];
    $request = Request::create('/');
    $request->setRouteResolver(fn () => $route);
    $request->setLaravelSession(app('session')->driver());

    expect(fn () => (new StaffPanelAccess($manifests))->handle($request, fn () => response('through')))
        ->toThrow(HttpException::class);
});
