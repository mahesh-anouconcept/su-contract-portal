<?php

/*
 * Ways around the contract scope, ownership checks or auditing. Each is banned in app/ except
 * where named: the one place that legitimately needs it.
 */

$banned = [
    'withoutGlobalScope' => ['/withoutGlobalScopes?\s*\(/', ['app/Audit/AuditChain.php']],
    'writes that skip model events' => [
        '/(saveQuietly|deleteQuietly|updateQuietly|forceDeleteQuietly|restoreQuietly|incrementQuietly|decrementQuietly|incrementEachQuietly|decrementEachQuietly|saveOrIgnore|withoutEvents|unsetEventDispatcher)\s*\(/',
        ['app/Models/Concerns/AuditedWrites.php'],
    ],
    'serialised models in jobs (restored without scopes)' => ['/SerializesModels/', []],
];

foreach ($banned as $what => [$pattern, $allowed]) {
    it("bans {$what} in app/", function () use ($pattern, $allowed) {
        $found = array_keys(array_filter(
            projectPhpFiles(['app']),
            fn (string $code, string $path) => preg_match($pattern, $code) === 1 && ! in_array($path, $allowed, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        expect($found)->toBe([]);
    });
}
