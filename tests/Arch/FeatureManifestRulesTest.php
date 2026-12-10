<?php

use App\Support\FeatureManifests;
use Filament\Pages\Page;
use Filament\Resources\Resource;

/** The real manifests. */
function realManifests(): FeatureManifests
{
    return FeatureManifests::fromDirectory(dirname(__DIR__, 2).'/app/Features');
}

/**
 * Loads manifests written to a throwaway folder, so the loader can be shown bad ones.
 *
 * @param  array<string, string>  $files  file name => PHP source
 */
function loadFixture(array $files): FeatureManifests
{
    $directory = sys_get_temp_dir().'/feature-manifests-'.bin2hex(random_bytes(6));
    mkdir($directory);

    try {
        foreach ($files as $name => $source) {
            file_put_contents("$directory/$name", $source);
        }

        return FeatureManifests::fromDirectory($directory);
    } finally {
        array_map('unlink', glob("$directory/*") ?: []);
        rmdir($directory);
    }
}

const STAFF_PAGE = 'App\\Filament\\Staff\\Pages\\ContractList';
const STAFF_OTHER_PAGE = 'App\\Filament\\Staff\\Pages\\ContractBuilder';

/** A manifest file that declares one staff page. */
function staffPageManifest(string $class = STAFF_PAGE, string $route = 'pages.one', string $extra = "'shield_exclude' => true"): string
{
    return "<?php return ['staff' => ['pages' => ['$class' => ['routes' => ['$route'], $extra]]]];";
}

it('loads every real manifest without error', function () {
    $manifests = realManifests();

    expect($manifests->staffPages())->not->toBeEmpty()
        ->and($manifests->clientPages())->not->toBeEmpty()
        ->and($manifests->areas())->not->toBeEmpty();
});

it('refuses a bad manifest', function (array $files, string $message) {
    expect(fn () => loadFixture($files))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not an array' => [['a.php' => '<?php return 1;'], 'must return an array'],
    'unknown top-level key' => [['a.php' => "<?php return ['pagez' => []];"], 'unknown key "pagez"'],
    'unknown page key' => [['a.php' => staffPageManifest(extra: "'shield_exclude' => true, 'oops' => 1")], 'unknown key "oops"'],
    'staff page without shield_exclude' => [['a.php' => "<?php return ['staff' => ['pages' => ['".STAFF_PAGE."' => ['routes' => ['pages.one']]]]];"], 'must set shield_exclude'],
    'page outside the staff folder' => [['a.php' => staffPageManifest('Lunar\\Admin\\Filament\\Pages\\Dashboard')], 'must be inside App\\Filament\\Staff\\'],
    'client page in the staff list' => [['a.php' => staffPageManifest('App\\Filament\\Client\\Pages\\Shop')], 'must be inside App\\Filament\\Staff\\'],
    'a page with no routes' => [['a.php' => "<?php return ['staff' => ['pages' => ['".STAFF_PAGE."' => ['routes' => [], 'shield_exclude' => true]]]];"], 'at least one route'],
    'the same page twice' => [['a.php' => staffPageManifest(), 'b.php' => staffPageManifest(route: 'pages.two')], 'is declared twice'],
    'the same route twice' => [['a.php' => staffPageManifest(), 'b.php' => staffPageManifest(STAFF_OTHER_PAGE)], 'is declared by both'],
    'staff resource without shield_manage' => [['a.php' => "<?php return ['staff' => ['resources' => ['App\\\\Filament\\\\Staff\\\\Resources\\\\Staff\\\\StaffResource' => ['routes' => ['resources.staff.index']]]]];"], 'must set shield_manage'],
    'a closure as a value' => [['a.php' => "<?php return ['bindings' => ['A' => fn () => 1]];"], 'must be a class name'],
    'the same port twice' => [['a.php' => "<?php return ['bindings' => ['A' => 'B']];", 'b.php' => "<?php return ['bindings' => ['A' => 'C']];"], 'is bound twice'],
    'the same area twice' => [['a.php' => areaManifest('Staff', 10, 'ViewAny:Staff'), 'b.php' => areaManifest('Staff', 20, 'Create:Staff')], 'is declared twice'],
    'two areas with one sort number' => [['a.php' => areaManifest('One', 10, 'ViewAny:Staff'), 'b.php' => areaManifest('Two', 10, 'Create:Staff')], 'same sort number'],
    'a bad permission name' => [['a.php' => areaManifest('One', 10, 'view staff')], 'bad permission name'],
    'action-only without a label' => [['a.php' => areaManifest('One', 10, 'ViewAny:Staff'), 'b.php' => "<?php return ['action_only' => ['Nope:Thing']];"], 'has no label in any permission area'],
    'a permission in two areas' => [['a.php' => areaManifest('One', 10, 'ViewAny:Staff'), 'b.php' => areaManifest('Two', 20, 'ViewAny:Staff')], 'appears in areas'],
    'action-only twice' => [['a.php' => "<?php return ['action_only' => ['A:B']];", 'b.php' => "<?php return ['action_only' => ['A:B']];"], 'is listed twice'],
]);

/** A manifest file that declares one permission area. */
function areaManifest(string $area, int $sort, string $permission): string
{
    return "<?php return ['permissions' => ['$area' => ['sort' => $sort, 'description' => 'Test area', 'labels' => ['$permission' => 'A label']]]];";
}

it('lets an allowlisted permission appear in two areas', function () {
    $manifests = loadFixture(['a.php' => areaManifest('One', 10, 'Update:Contract'), 'b.php' => areaManifest('Two', 20, 'Update:Contract')]);

    expect($manifests->areas())->toHaveCount(2);
});

it('puts areas in sort order and keeps each manifest in file-name order', function () {
    $manifests = loadFixture([
        'b.php' => areaManifest('Second', 20, 'Create:Staff'),
        'a.php' => areaManifest('First', 30, 'ViewAny:Staff'),
        'c.php' => areaManifest('Third', 10, 'Update:Staff'),
    ]);

    expect(array_keys($manifests->areas()))->toBe(['Third', 'Second', 'First']);
});

it('declares every route once, on a page or resource in its own panel folder', function () {
    $manifests = realManifests();

    foreach ([$manifests->staffRoutes(), $manifests->clientRoutes()] as $routes) {
        expect($routes)->toBe(array_values(array_unique($routes)));
    }

    foreach ([...array_keys($manifests->staffPages()), ...array_keys($manifests->staffResources())] as $class) {
        expect($class)->toStartWith('App\\Filament\\Staff\\');
    }

    foreach ([...array_keys($manifests->clientPages()), ...array_keys($manifests->clientResources())] as $class) {
        expect($class)->toStartWith('App\\Filament\\Client\\');
    }
});

it('declares only real pages and resources', function () {
    $manifests = realManifests();

    foreach ([...array_keys($manifests->staffPages()), ...array_keys($manifests->clientPages())] as $class) {
        expect(class_exists($class))->toBeTrue("$class does not exist")
            ->and(is_subclass_of($class, Page::class))->toBeTrue("$class is not a Filament page");
    }

    foreach ([...array_keys($manifests->staffResources()), ...array_keys($manifests->clientResources())] as $class) {
        expect(class_exists($class))->toBeTrue("$class does not exist")
            ->and(is_subclass_of($class, Resource::class))->toBeTrue("$class is not a Filament resource");
    }
});

it('gives every declared page its own canAccess() check, never Filament\'s open default', function () {
    $manifests = realManifests();

    foreach ([...array_keys($manifests->staffPages()), ...array_keys($manifests->clientPages())] as $page) {
        $method = (new ReflectionClass($page))->getMethod('canAccess');
        $declaring = $method->getDeclaringClass()->getName();

        expect($declaring)->not->toStartWith('Filament\\', "$page uses Filament's default canAccess(), which lets anyone in")
            ->and($declaring)->not->toStartWith('Lunar\\', "$page uses Lunar's canAccess()")
            ->and(str_starts_with((string) $method->getFileName(), dirname(__DIR__, 2).'/app/'))->toBeTrue("$page takes canAccess() from outside app/");
    }
});

it('leaves no page or resource in the panel folders undeclared', function () {
    $manifests = realManifests();
    $root = dirname(__DIR__, 2).'/app/Filament';
    $declared = [
        'Staff' => [...array_keys($manifests->staffPages()), ...array_keys($manifests->staffResources())],
        'Client' => [...array_keys($manifests->clientPages()), ...array_keys($manifests->clientResources())],
    ];

    foreach ($declared as $panel => $classes) {
        foreach (['Pages' => Page::class, 'Resources' => Resource::class] as $folder => $base) {
            $files = $folder === 'Pages' ? glob("$root/$panel/Pages/*.php") : glob("$root/$panel/Resources/*/*.php");

            foreach ($files ?: [] as $file) {
                $class = 'App\\Filament\\'.$panel.'\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen("$root/$panel/")));

                if (class_exists($class) && is_subclass_of($class, $base)) {
                    expect(in_array($class, $classes, true))->toBeTrue("$class is not declared in any manifest in app/Features");
                }
            }
        }
    }
});
