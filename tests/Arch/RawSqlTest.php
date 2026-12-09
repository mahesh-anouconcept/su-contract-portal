<?php

/*
 * Raw SQL bypasses bindings and the contract scope. Every use needs lead review.
 * Allowlist entries are counted: "relative/path.php" => ['count' => N, 'reason' => '...'].
 * Adding another raw call to an allowed file raises the count and fails until reviewed.
 */

const RAW_SQL_PATTERNS = [
    // Query builder raw methods
    '/->\s*(whereRaw|orWhereRaw|selectRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw)\s*\(/',
    // DB facade raw calls, directly or through DB::connection(...)
    '/DB::\s*(connection\s*\([^)]*\)\s*->\s*)?(raw|select|selectOne|scalar|selectResultSets|cursor|statement|unprepared|insert|update|delete|affectingStatement)\s*\(/',
    // Connection-instance methods that only take SQL
    '/->\s*(selectOne|scalar|selectResultSets|statement|unprepared|affectingStatement|getPdo|getReadPdo)\s*\(/',
    // Connection-instance select/insert/update/delete given an SQL string
    '/->\s*(select|insert|update|delete|cursor)\s*\(\s*[\'"]\s*(select|insert|update|delete|with)\b/i',
];

function rawSqlCounts(string $root): array
{
    $counts = [];
    foreach (['app', 'bootstrap', 'config', 'database', 'routes'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/bootstrap/cache/')) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            $hits = 0;
            foreach (RAW_SQL_PATTERNS as $pattern) {
                $hits += preg_match_all($pattern, $code);
            }
            if ($hits > 0) {
                $counts[substr($file->getPathname(), strlen($root) + 1)] = $hits;
            }
        }
    }

    return $counts;
}

it('uses no raw SQL beyond the reviewed allowlist', function () {
    $allowed = array_map(fn (array $entry) => $entry['count'], require __DIR__.'/raw-sql-allowlist.php');

    $unreviewed = array_filter(
        rawSqlCounts(dirname(__DIR__, 2)),
        fn (int $count, string $path) => $count > ($allowed[$path] ?? 0),
        ARRAY_FILTER_USE_BOTH,
    );

    expect($unreviewed)->toBe([]);
});
