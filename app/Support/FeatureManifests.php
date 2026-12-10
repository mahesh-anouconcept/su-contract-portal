<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Reads the feature manifests (one file per feature in app/Features) and checks them.
 *
 * A manifest is a PHP file that returns an array with any of these keys:
 *  - `staff` and `client`: `pages` and `resources`, each a map of class => entry.
 *      A page entry has `routes` (route names after the panel prefix, for example `pages.contracts`).
 *      A staff page also has `shield_exclude` (true or false, always explicit).
 *      A resource entry has `routes`; a staff resource also has `shield_manage` (Shield's methods).
 *  - `permissions`: area name => `sort`, `description` and `labels` (permission name => label).
 *  - `action_only`: permission names used by actions that have no Shield screen.
 *  - `bindings`: port interface => the class that serves it.
 *
 * Every declared page and resource must sit in App\Filament\Staff or App\Filament\Client. This
 * loader checks the class names only. At runtime, StaffPanelAccess also checks that the route being
 * served belongs to the class that declares it, so a manifest cannot open a Lunar route by naming
 * one. The client `routes` key is checked by tests only (ClientRoutesTest): there is no client
 * allow-list at runtime, and client pages rely on their own canAccess() and the contract middleware.
 * An unknown key, a duplicate or a wrong type throws.
 *
 * This class is plain PHP on purpose: no facades, no config(), no closures and no cache. The Shield
 * config reads it before facades exist, and tests can load a fixture directory.
 */
final class FeatureManifests
{
    private const KEYS = ['staff', 'client', 'permissions', 'action_only', 'bindings'];

    /** Permissions that may appear in more than one area. Any other repeat throws. */
    private const SHARED_PERMISSIONS = ['Update:Contract'];

    private const STAFF_NAMESPACE = 'App\\Filament\\Staff\\';

    private const CLIENT_NAMESPACE = 'App\\Filament\\Client\\';

    /**
     * @param  array<class-string, array{routes: list<string>, shield_exclude: bool}>  $staffPages
     * @param  array<class-string, array{routes: list<string>, shield_manage: list<string>}>  $staffResources
     * @param  array<class-string, array{routes: list<string>}>  $clientPages
     * @param  array<class-string, array{routes: list<string>}>  $clientResources
     * @param  array<string, array{description: string, permissions: array<string, string>}>  $areas
     * @param  list<string>  $actionOnly
     * @param  array<class-string, class-string>  $bindings
     */
    private function __construct(
        private readonly array $staffPages,
        private readonly array $staffResources,
        private readonly array $clientPages,
        private readonly array $clientResources,
        private readonly array $areas,
        private readonly array $actionOnly,
        private readonly array $bindings,
    ) {}

    /** Loads every manifest in the directory, in file-name order. */
    public static function fromDirectory(string $directory): self
    {
        $files = glob(rtrim($directory, '/').'/*.php');
        $files = $files === false ? [] : $files;
        sort($files);

        $staff = ['pages' => [], 'resources' => []];
        $client = ['pages' => [], 'resources' => []];
        $areas = [];
        $actionOnly = [];
        $bindings = [];

        foreach ($files as $file) {
            $name = basename($file);
            $manifest = self::read($file);

            if (! is_array($manifest)) {
                throw new InvalidArgumentException("Feature manifest $name must return an array.");
            }

            self::rejectUnknown($manifest, self::KEYS, $name);

            foreach (['staff' => self::STAFF_NAMESPACE, 'client' => self::CLIENT_NAMESPACE] as $panel => $namespace) {
                $declared = self::map($manifest[$panel] ?? [], "$name: $panel");
                self::rejectUnknown($declared, ['pages', 'resources'], "$name: $panel");

                foreach (['pages', 'resources'] as $kind) {
                    foreach (self::map($declared[$kind] ?? [], "$name: $panel.$kind") as $class => $entry) {
                        $entry = self::entry($panel, $kind, (string) $class, $entry, $namespace, $name);

                        if ($panel === 'staff') {
                            self::claim($staff[$kind], (string) $class, $entry, $name);
                        } else {
                            self::claim($client[$kind], (string) $class, $entry, $name);
                        }
                    }
                }
            }

            foreach (self::map($manifest['permissions'] ?? [], "$name: permissions") as $area => $definition) {
                if (isset($areas[$area])) {
                    throw new InvalidArgumentException("Permission area \"$area\" is declared twice (second time in $name).");
                }
                $areas[(string) $area] = self::area((string) $area, $definition, $name);
            }

            foreach (self::strings($manifest['action_only'] ?? [], "$name: action_only") as $permission) {
                if (in_array($permission, $actionOnly, true)) {
                    throw new InvalidArgumentException("Action-only permission $permission is listed twice (second time in $name).");
                }
                $actionOnly[] = $permission;
            }

            foreach (self::map($manifest['bindings'] ?? [], "$name: bindings") as $port => $service) {
                if (! is_string($service) || $service === '') {
                    throw new InvalidArgumentException("$name: binding for $port must be a class name.");
                }
                if (isset($bindings[$port])) {
                    throw new InvalidArgumentException("Port $port is bound twice (second time in $name).");
                }
                $bindings[(string) $port] = $service;
            }
        }

        self::checkRoutesAreUnique($staff, $client);
        self::checkSortsAreUnique($areas);
        self::checkPermissionsAreNotShared($areas);
        self::checkActionOnlyAreKnown($areas, $actionOnly);

        uasort($areas, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return new self(
            $staff['pages'],
            $staff['resources'],
            $client['pages'],
            $client['resources'],
            array_map(fn (array $area): array => ['description' => $area['description'], 'permissions' => $area['permissions']], $areas),
            $actionOnly,
            $bindings,
        );
    }

    /** @return array<class-string, array{routes: list<string>, shield_exclude: bool}> */
    public function staffPages(): array
    {
        return $this->staffPages;
    }

    /** @return array<class-string, array{routes: list<string>, shield_manage: list<string>}> */
    public function staffResources(): array
    {
        return $this->staffResources;
    }

    /** @return array<class-string, array{routes: list<string>}> */
    public function clientPages(): array
    {
        return $this->clientPages;
    }

    /** @return array<class-string, array{routes: list<string>}> */
    public function clientResources(): array
    {
        return $this->clientResources;
    }

    /**
     * Staff route names (after the panel prefix) that the declared pages and resources own.
     *
     * @return list<string>
     */
    public function staffRoutes(): array
    {
        return self::routesOf([...$this->staffPages, ...$this->staffResources]);
    }

    /**
     * Client route names (after the panel prefix) that the declared pages and resources own.
     *
     * @return list<string>
     */
    public function clientRoutes(): array
    {
        return self::routesOf([...$this->clientPages, ...$this->clientResources]);
    }

    /**
     * The class that declares each staff route (name after the panel prefix => page or resource class).
     *
     * @return array<string, class-string>
     */
    public function staffRouteOwners(): array
    {
        $owners = [];

        foreach ([...$this->staffPages, ...$this->staffResources] as $class => $entry) {
            foreach ($entry['routes'] as $route) {
                $owners[$route] = $class;
            }
        }

        return $owners;
    }

    /** @return list<class-string> */
    public function shieldExcludedPages(): array
    {
        return array_keys(array_filter($this->staffPages, fn (array $page): bool => $page['shield_exclude']));
    }

    /** @return array<class-string, list<string>> */
    public function shieldManagedResources(): array
    {
        return array_map(fn (array $resource): array => $resource['shield_manage'], array_filter($this->staffResources, fn (array $resource): bool => $resource['shield_manage'] !== []));
    }

    /**
     * Permission areas in display order.
     *
     * @return array<string, array{description: string, permissions: array<string, string>}>
     */
    public function areas(): array
    {
        return $this->areas;
    }

    /** @return list<string> */
    public function actionOnly(): array
    {
        return $this->actionOnly;
    }

    /** @return array<class-string, class-string> */
    public function bindings(): array
    {
        return $this->bindings;
    }

    private static function read(string $file): mixed
    {
        return require $file;
    }

    /**
     * @param  array<array-key, mixed>  $declared
     * @param  list<string>  $allowed
     */
    private static function rejectUnknown(array $declared, array $allowed, string $where): void
    {
        foreach (array_keys($declared) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("Feature manifest $where has an unknown key \"$key\".");
            }
        }
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value, string $where): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Feature manifest $where must be an array.");
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value, string $where): array
    {
        $value = self::map($value, $where);

        if (! array_is_list($value) || array_filter($value, fn (mixed $item): bool => ! is_string($item) || $item === '') !== []) {
            throw new InvalidArgumentException("Feature manifest $where must be a list of non-empty strings.");
        }

        return $value;
    }

    /**
     * @return array{routes: list<string>, shield_exclude?: bool, shield_manage?: list<string>}
     */
    private static function entry(string $panel, string $kind, string $class, mixed $entry, string $namespace, string $file): array
    {
        $where = "$file: $panel.$kind $class";

        if (! str_starts_with($class, $namespace)) {
            throw new InvalidArgumentException("$where must be inside $namespace.");
        }

        $entry = self::map($entry, $where);
        $shieldKey = $kind === 'pages' ? 'shield_exclude' : 'shield_manage';
        self::rejectUnknown($entry, $panel === 'staff' ? ['routes', $shieldKey] : ['routes'], $where);

        $routes = self::strings($entry['routes'] ?? null, "$where routes");

        if ($routes === []) {
            throw new InvalidArgumentException("$where must declare at least one route.");
        }

        if ($panel === 'client') {
            return ['routes' => $routes];
        }

        if ($kind === 'pages') {
            if (! array_key_exists('shield_exclude', $entry) || ! is_bool($entry['shield_exclude'])) {
                throw new InvalidArgumentException("$where must set shield_exclude to true or false.");
            }

            return ['routes' => $routes, 'shield_exclude' => $entry['shield_exclude']];
        }

        if (! array_key_exists('shield_manage', $entry)) {
            throw new InvalidArgumentException("$where must set shield_manage (an empty list keeps it out of Shield).");
        }

        return ['routes' => $routes, 'shield_manage' => self::strings($entry['shield_manage'], "$where shield_manage")];
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     * @param  array<string, mixed>  $entry
     */
    private static function claim(array &$bucket, string $class, array $entry, string $file): void
    {
        if (isset($bucket[$class])) {
            throw new InvalidArgumentException("$class is declared twice (second time in $file).");
        }

        $bucket[$class] = $entry;
    }

    /** @return array{sort: int, description: string, permissions: array<string, string>} */
    private static function area(string $area, mixed $definition, string $file): array
    {
        $where = "$file: permissions \"$area\"";
        $definition = self::map($definition, $where);
        self::rejectUnknown($definition, ['sort', 'description', 'labels'], $where);

        if (! is_int($definition['sort'] ?? null) || ! is_string($definition['description'] ?? null) || $definition['description'] === '') {
            throw new InvalidArgumentException("Feature manifest $where needs an integer sort and a description.");
        }

        $labels = self::map($definition['labels'] ?? null, "$where labels");

        if ($labels === []) {
            throw new InvalidArgumentException("Feature manifest $where needs at least one label.");
        }

        foreach ($labels as $permission => $label) {
            if (! is_string($permission) || preg_match('/^[A-Z][A-Za-z]*:[A-Z][A-Za-z]*$/', $permission) !== 1 || ! is_string($label) || $label === '') {
                throw new InvalidArgumentException("Feature manifest $where has a bad permission name or label (\"$permission\").");
            }
        }

        return ['sort' => $definition['sort'], 'description' => $definition['description'], 'permissions' => $labels];
    }

    /**
     * @param  array{pages: array<string, array{routes: list<string>}>, resources: array<string, array{routes: list<string>}>}  $staff
     * @param  array{pages: array<string, array{routes: list<string>}>, resources: array<string, array{routes: list<string>}>}  $client
     */
    private static function checkRoutesAreUnique(array $staff, array $client): void
    {
        foreach (['staff' => $staff, 'client' => $client] as $panel => $declared) {
            $owners = [];

            foreach ([...$declared['pages'], ...$declared['resources']] as $class => $entry) {
                foreach ($entry['routes'] as $route) {
                    if (isset($owners[$route])) {
                        throw new InvalidArgumentException("The $panel route $route is declared by both {$owners[$route]} and $class.");
                    }
                    $owners[$route] = $class;
                }
            }
        }
    }

    /** @param  array<string, array{sort: int}>  $areas */
    private static function checkSortsAreUnique(array $areas): void
    {
        $seen = [];

        foreach ($areas as $name => $area) {
            if (isset($seen[$area['sort']])) {
                throw new InvalidArgumentException("Permission areas \"{$seen[$area['sort']]}\" and \"$name\" use the same sort number.");
            }
            $seen[$area['sort']] = $name;
        }
    }

    /** @param  array<string, array{permissions: array<string, string>}>  $areas */
    private static function checkPermissionsAreNotShared(array $areas): void
    {
        $seen = [];

        foreach ($areas as $name => $area) {
            foreach (array_keys($area['permissions']) as $permission) {
                if (isset($seen[$permission]) && ! in_array($permission, self::SHARED_PERMISSIONS, true)) {
                    throw new InvalidArgumentException("Permission $permission appears in areas \"{$seen[$permission]}\" and \"$name\". Only an allowlisted permission may be shared.");
                }
                $seen[$permission] = $name;
            }
        }
    }

    /**
     * @param  array<string, array{permissions: array<string, string>}>  $areas
     * @param  list<string>  $actionOnly
     */
    private static function checkActionOnlyAreKnown(array $areas, array $actionOnly): void
    {
        $known = [];

        foreach ($areas as $area) {
            $known = [...$known, ...array_keys($area['permissions'])];
        }

        foreach ($actionOnly as $permission) {
            if (! in_array($permission, $known, true)) {
                throw new InvalidArgumentException("Action-only permission $permission has no label in any permission area.");
            }
        }
    }

    /**
     * @param  array<string, array{routes: list<string>}>  $declared
     * @return list<string>
     */
    private static function routesOf(array $declared): array
    {
        return array_merge(...array_column($declared, 'routes') ?: [[]]);
    }
}
