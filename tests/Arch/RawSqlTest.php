<?php

/*
 * Raw SQL bypasses bindings and the contract scope. Every use needs lead review.
 * The allowlist names each reviewed line exactly (once per occurrence), so a new or changed line fails until reviewed.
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
function rawSqlLines(): array
{
    $found = [];
    foreach (projectPhpFiles(['app', 'bootstrap', 'config', 'database', 'routes']) as $path => $code) {
        foreach (explode("\n", $code) as $line) {
            foreach (RAW_SQL_PATTERNS as $pattern) {
                if (preg_match($pattern, $line)) {
                    $found[$path][] = trim($line);
                    break;
                }
            }
        }
    }

    return $found;
}

it('uses no raw SQL beyond the reviewed allowlist', function () {
    $allowed = require __DIR__.'/raw-sql-allowlist.php';
    $unreviewed = [];

    foreach (rawSqlLines() as $path => $lines) {
        $reviewed = array_column($allowed[$path] ?? [], 0);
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
