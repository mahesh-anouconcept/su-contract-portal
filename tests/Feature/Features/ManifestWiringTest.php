<?php

use App\Auth\StaffPermissions;
use App\Lunar\StaffDashboard;
use App\Support\FeatureManifests;
use Filament\Facades\Filament;

/**
 * Keeps what the manifests declare equal to what the application actually registers, so a manifest
 * line is never decoration and a registration never hides outside a manifest.
 */

/** @return list<string> */
function onlyOurs(array $classes): array
{
    // App\Lunar\StaffDashboard replaces Lunar's own dashboard page; it is not a feature page.
    $ours = array_values(array_filter($classes, fn (string $class): bool => str_starts_with($class, 'App\\') && $class !== StaffDashboard::class));
    sort($ours);

    return $ours;
}

it('registers on the staff panel exactly the pages and resources the manifests declare', function () {
    $manifests = app(FeatureManifests::class);
    $panel = Filament::getPanel('lunar');
    $pages = array_keys($manifests->staffPages());
    $resources = array_keys($manifests->staffResources());
    sort($pages);
    sort($resources);

    expect(onlyOurs($panel->getPages()))->toBe($pages)
        ->and(onlyOurs($panel->getResources()))->toBe($resources);
});

it('registers on the client panel exactly the pages and resources the manifests declare', function () {
    $manifests = app(FeatureManifests::class);
    $panel = Filament::getPanel('portal');
    $pages = array_keys($manifests->clientPages());
    $resources = array_keys($manifests->clientResources());
    sort($pages);
    sort($resources);

    expect(onlyOurs($panel->getPages()))->toBe($pages)
        ->and(onlyOurs($panel->getResources()))->toBe($resources);
});

it('binds every port to the class its manifest names', function () {
    $bindings = app(FeatureManifests::class)->bindings();

    expect($bindings)->not->toBeEmpty();

    foreach ($bindings as $port => $service) {
        expect(app($port))->toBeInstanceOf($service);
    }
});

it('excludes from Shield exactly the staff pages whose manifest says so, and manages the declared resources', function () {
    $manifests = app(FeatureManifests::class);
    $excluded = config('filament-shield.pages.exclude');

    foreach ($manifests->staffPages() as $page => $entry) {
        expect(in_array($page, $excluded, true))->toBe($entry['shield_exclude'], "$page: shield_exclude does not match the Shield config");
    }

    expect(config('filament-shield.resources.manage'))->toBe($manifests->shieldManagedResources());
});

it('labels every permission, in an area each, and keeps action-only names among them', function () {
    $names = StaffPermissions::names();

    expect($names)->toBe(array_values(array_unique($names)))
        ->and(array_diff(StaffPermissions::actionOnly(), $names))->toBe([]);

    foreach ($names as $name) {
        expect(StaffPermissions::label($name))->not->toBe($name);
    }
});
