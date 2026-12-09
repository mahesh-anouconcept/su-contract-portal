<?php

/*
 * Raw SQL bypasses bindings and the contract scope. Every use needs lead review:
 * add "relative/path.php" => 'reason' to raw-sql-allowlist.php in the same pull request.
 */

it('uses no raw SQL outside the reviewed allowlist', function () {
    $allowed = require __DIR__.'/raw-sql-allowlist.php';
    $pattern = '/->\s*(whereRaw|orWhereRaw|selectRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw)\s*\(|'
        .'DB::\s*(raw|select|selectOne|statement|unprepared|insert|update|delete|affectingStatement)\s*\(|'
        .'->\s*getPdo\s*\(/';

    $root = dirname(__DIR__, 2);
    $found = [];

    foreach (['app', 'database', 'routes', 'config'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (preg_match($pattern, file_get_contents($file->getPathname())) && ! array_key_exists($relative, $allowed)) {
                $found[] = $relative;
            }
        }
    }

    expect($found)->toBe([]);
});
