<?php

use App\Http\Middleware\ClientPanelAccess;
use App\Models\User;
use App\Support\FeatureManifests;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

const CLIENT_PREFIX = 'filament.portal.';

/** @return array<string, LaravelRoute> client panel routes behind the client access middleware, by name after the prefix */
function guardedClientRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();

        if (str_starts_with($name, CLIENT_PREFIX) && in_array(ClientPanelAccess::class, $route->gatherMiddleware(), true)) {
            $routes[substr($name, strlen(CLIENT_PREFIX))] = $route;
        }
    }

    return $routes;
}

it('resolves every declared client route to the page or resource it is declared under', function () {
    $manifests = app(FeatureManifests::class);
    $routes = guardedClientRoutes();

    foreach ($manifests->clientPages() as $page => $entry) {
        foreach ($entry['routes'] as $name) {
            expect(array_key_exists($name, $routes))->toBeTrue("$page declares $name, which is not a client route")
                ->and($routes[$name]->getActionName())->toBe($page);
        }
    }

    foreach ($manifests->clientResources() as $resource => $entry) {
        foreach ($entry['routes'] as $name) {
            expect(array_key_exists($name, $routes))->toBeTrue("$resource declares $name, which is not a client route")
                ->and($routes[$name]->getActionName())->toStartWith(substr($resource, 0, strrpos($resource, '\\') + 1));
        }
    }
});

it('declares every client page and resource route that the application serves from App\Filament\Client', function () {
    $declared = app(FeatureManifests::class)->clientRoutes();

    foreach (guardedClientRoutes() as $name => $route) {
        if (str_starts_with($route->getActionName(), 'App\\Filament\\Client\\')) {
            expect($declared)->toContain($name);
        }
    }
});

it('refuses a signed-in person with no contract membership on every declared client page and resource', function () {
    $user = User::factory()->create();
    $user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $this->actingAs($user, 'web');
    $routes = guardedClientRoutes();

    foreach (app(FeatureManifests::class)->clientRoutes() as $name) {
        $parameters = array_fill_keys($routes[$name]->parameterNames(), 1);

        $this->get(route(CLIENT_PREFIX.$name, $parameters))->assertForbidden();
    }
});
