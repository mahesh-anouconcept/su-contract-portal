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
