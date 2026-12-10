<?php

/*
 * Ways around the contract scope, ownership checks or auditing. Each is banned in app/ except
 * where named: the one place that legitimately needs it.
 */

$banned = [
    'withoutGlobalScope' => ['/withoutGlobalScopes?\s*\(/', ['app/Audit/AuditChain.php', 'app/Auth/ClientMembership.php', 'app/Payments/SavedPayableOrders.php', 'app/Orders/StaffOrderReader.php']],
    'writes that skip model events' => [
        '/(\w+Quietly|saveOrIgnore|withoutEvents|unsetEventDispatcher)\s*\(/',
        ['app/Models/Concerns/AuditedWrites.php'],
    ],
    // Also refused at runtime: audited models' relations are GuardedHasMany/GuardedBelongsTo.
    'relationship touches and raw updates (unscoped, no events)' => [
        '/rawUpdate\s*\(|\)\s*->\s*touch\s*\(|\$touches\s*=/',
        ['app/Models/Concerns/AuditedWrites.php', 'app/Models/Relations/GuardedHasMany.php', 'app/Models/Relations/GuardedBelongsTo.php'],
    ],
    'serialised models in jobs (restored without scopes)' => ['/SerializesModels/', []],
    // Their base query() has no bulk-write guard; app code uses App\Lunar\Models\Price, CustomerGroup, Cart and CartLine.
    'Lunar base Price, CustomerGroup, Cart and CartLine classes (unguarded bulk writes)' => [
        '/(?<!App\\\\)Lunar\\\\Models\\\\(Price|CustomerGroup|Cart|CartLine)\\b/',
        [
            'app/Lunar/LunarCoreServiceProvider.php', 'app/Lunar/Models/Price.php', 'app/Lunar/Models/CustomerGroup.php',
            'app/Lunar/Models/Cart.php', 'app/Lunar/Models/CartLine.php',
        ],
    ],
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

/*
 * Task 11A: staff screens never read contracts themselves. They ask App\Auth\StaffContracts, which
 * returns only the contracts the signed-in staff member may see (the contract picker, the
 * `?contract=` link, the record id and the per-request check all go through it).
 */
it('keeps raw contract lookups out of the staff screens', function () {
    $allowed = [
        // Opens only through WorksInOneContract (StaffContracts, checked on every request); the lookups
        // are by the id that trait already checked. Switch to StaffContracts when this page is next edited.
        'app/Filament/Staff/Pages/ContractBrandPage.php',
    ];

    $found = array_keys(array_filter(
        projectPhpFiles(['app/Filament/Staff']),
        fn (string $code, string $path) => preg_match('/(?<![\w\\\\])Contract::(query|find|findOrFail|where|all|on|with|whereKey)\s*\(/', $code) === 1 && ! in_array($path, $allowed, true),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($found)->toBe([]);
});
