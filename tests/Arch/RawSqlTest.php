<?php

/*
 * Raw SQL bypasses bindings and the contract scope. Every use needs lead review.
 * The allowlist names each reviewed line exactly, so a new or changed line fails until reviewed.
 * Getting a connection object is flagged too: on a connection, ->select($sql) is raw SQL.
 */

const RAW_SQL_PATTERNS = [
    // Query builder raw methods
    '/->\s*(whereRaw|orWhereRaw|selectRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw)\s*\(/',
    // DB facade raw calls
    '/DB::\s*(raw|select|selectOne|scalar|selectResultSets|cursor|statement|unprepared|insert|update|delete|affectingStatement)\s*\(/',
    // Obtaining a connection object, which accepts raw SQL
    '/DB::\s*connection\s*\(|->\s*getConnection\s*\(|->\s*(getPdo|getReadPdo)\s*\(/',
    // Connection-only methods
    '/->\s*(selectOne|scalar|selectResultSets|statement|unprepared|affectingStatement)\s*\(/',
    // select/insert/update/delete/cursor given an SQL string
    '/->\s*(select|insert|update|delete|cursor)\s*\(\s*[\'"]\s*(select|insert|update|delete|with)\b/i',
];

/** @return array<string, list<string>> path => matching lines (trimmed), each line once */
function rawSqlLines(string $root): array
{
    $found = [];
    foreach (['app', 'bootstrap', 'config', 'database', 'routes'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/bootstrap/cache/')) {
                continue;
            }
            foreach (file($file->getPathname()) as $line) {
                foreach (RAW_SQL_PATTERNS as $pattern) {
                    if (preg_match($pattern, $line)) {
                        $found[substr($file->getPathname(), strlen($root) + 1)][] = trim($line);
                        break;
                    }
                }
            }
        }
    }

    return $found;
}

it('uses no raw SQL beyond the reviewed allowlist', function () {
    $allowed = require __DIR__.'/raw-sql-allowlist.php';
    $unreviewed = [];

    foreach (rawSqlLines(dirname(__DIR__, 2)) as $path => $lines) {
        $reviewed = array_keys($allowed[$path] ?? []);
        foreach ($lines as $line) {
            $index = array_search($line, $reviewed, true);
            if ($index === false) {
                $unreviewed[$path][] = $line;
            } else {
                unset($reviewed[$index]); // each reviewed line covers one occurrence
            }
        }
    }

    expect($unreviewed)->toBe([]);
});
