<?php

/*
 * The staff catalogue screens (task 18) never write on their own: they call the writers in
 * app/Lunar/Staff, which write one audited model at a time. Bulk and query-builder writes skip the
 * audit, so they are banned from both, and the writers use only the audited model classes.
 */

$screens = ['app/Filament/Staff/Resources/Products', 'app/Filament/Staff/Pages'];
$writers = ['app/Lunar/Staff'];

/** Only the catalogue's own files: the staff Pages folder also holds other tasks' pages, which have their own rules. */
$catalogueOnly = fn (array $files): array => array_filter(
    $files,
    fn (string $path): bool => ! str_starts_with($path, 'app/Filament/Staff/Pages/') || $path === 'app/Filament/Staff/Pages/ContractCatalogue.php',
    ARRAY_FILTER_USE_KEY,
);

it('keeps every write out of the staff catalogue screens', function () use ($screens, $catalogueOnly) {
    $found = array_keys(array_filter(
        $catalogueOnly(projectPhpFiles($screens)),
        // A call to a writer (app(ProductWrites::class)->update(...)) is the one allowed way to write.
        fn (string $code): bool => preg_match('/->\s*(update|delete|forceDelete|insert|insertGetId|upsert|updateOrInsert|increment|decrement|truncate|save|create|forceCreate|sync|attach|detach)\s*\(|DB::(table|update|insert|delete|statement)\s*\(/', (string) preg_replace('/app\(\w+::class\)\s*->\s*\w+\(/', '', $code)) === 1,
    ));

    expect($found)->toBe([]);
});

it('bans bulk and query-builder writes in the staff catalogue writers', function () use ($writers) {
    $found = array_keys(array_filter(
        projectPhpFiles($writers),
        fn (string $code): bool => preg_match('/->\s*(update|insert|insertGetId|upsert|updateOrInsert|increment|decrement|truncate|forceDelete)\s*\(|DB::(table|update|insert|delete|statement|unprepared)\s*\(/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

it('uses only the audited product, variant and media classes in the staff catalogue code', function () use ($screens, $writers, $catalogueOnly) {
    $found = array_keys(array_filter(
        $catalogueOnly(projectPhpFiles([...$screens, ...$writers])),
        fn (string $code): bool => preg_match('/(?<!App\\\\)Lunar\\\\Models\\\\(Product|ProductVariant)\b(?!Option|Type|Association)|MediaCollections\\\\Models\\\\Media\b/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

/*
 * Every staff and client screen (pages, resources and the shared screen code) writes only through
 * the services and writers, which write one audited model at a time. A bulk or query-builder write
 * skips the audit, so it is banned from all of them. Calling a writer as app(Service::class)->save()
 * is the allowed way. The only other writes are the model calls named here, each with its reason.
 */
const SCREEN_WRITE_ALLOW_LIST = [
    'app/Filament/Staff/Pages/ContractBuilder.php' => [
        'if (Outcome::run(fn () => $parts->save($name, $blocks, $by, $this->loaded[$name->value] ?? \'\'), "{$name->label()} saved")) {' => '$parts is the ContractParts service (a writer), not a model.',
    ],
    'app/Filament/Staff/Pages/Concerns/EditsContractDetails.php' => [
        '$parts->save($part, $given, $this->staff(), $this->loaded[$part->value] ?? \'\');' => '$parts is the ContractParts service (a writer: lock, stale token, permission, audit), not a model.',
        '$service->save($membership, $values, $this->staff());' => '$service is the PersonFieldValues service (a writer: permission, contract and ownership re-checked, row lock, audit), not a model.',
        '$parts->save($part, [...$stored, [\'type\' => \'products\', \'key\' => null, \'data\' => []]], $this->staff(), $parts->token($part));' => '$parts is the ContractParts service (a writer), adding the empty product-selection block through the audited path.',
    ],
    'app/Filament/Auth/AuditedAppAuthentication.php' => [
        '$person->forceFill([\'session_version\' => $version])->save();' => 'Saves one Eloquent user or staff model, so the model audit runs. It ends the person\'s other sessions after a two-step code change, under a row lock.',
    ],
    'app/Filament/Auth/ResetPassword.php' => [
        '])->save();' => 'Closes the forceFill of one Eloquent user (new password hash, remember token cleared), so the model audit runs. Reached only after the reset token and panel access checks.',
    ],
];

it('keeps bulk and query-builder writes out of every staff and client screen', function () {
    // Staff, Client, Concerns and Auth folders, plus the top-level app/Filament/*.php files (shared screen code).
    $topLevel = array_filter(projectPhpFiles(['app/Filament']), fn (string $path): bool => substr_count($path, '/') === 2, ARRAY_FILTER_USE_KEY);
    $screens = [...projectPhpFiles(['app/Filament/Staff', 'app/Filament/Client', 'app/Filament/Concerns', 'app/Filament/Auth']), ...$topLevel];
    $write = '/->\s*(update|delete|forceDelete|restore|insert|insertGetId|upsert|updateOrInsert|updateOrCreate|firstOrCreate|increment|decrement|truncate|save|create|forceCreate|sync|attach|detach)\s*\(|DB::(table|update|insert|delete|statement|unprepared)\s*\(/';
    $found = [];

    foreach ($screens as $path => $code) {
        $code = (string) preg_replace('/app\(\w+::class\)\s*->\s*\w+\(/', '', $code);

        foreach (preg_split('/\R/', $code) ?: [] as $line) {
            if (preg_match($write, $line) === 1 && ! isset(SCREEN_WRITE_ALLOW_LIST[$path][trim($line)])) {
                $found[] = $path.': '.trim($line);
            }
        }
    }

    expect($found)->toBe([]);
});

it('allows a screen write only when the allow-list still matches a real line', function () {
    $screens = projectPhpFiles(['app/Filament/Staff', 'app/Filament/Client', 'app/Filament/Concerns', 'app/Filament/Auth']);
    $stale = [];

    foreach (SCREEN_WRITE_ALLOW_LIST as $path => $lines) {
        foreach (array_keys($lines) as $line) {
            $present = array_filter(preg_split('/\R/', $screens[$path] ?? '') ?: [], fn (string $code): bool => trim($code) === $line);

            if ($present === []) {
                $stale[] = $path.': '.$line;
            }
        }
    }

    expect($stale)->toBe([]);
});
