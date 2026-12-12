<?php

/*
 * Ways around the contract scope, ownership checks or auditing. Each is banned in app/ except
 * where named: the one place that legitimately needs it.
 */

$banned = [
    'withoutGlobalScope' => ['/withoutGlobalScopes?\s*\(/', ['app/Audit/AuditChain.php', 'app/Auth/ActingOnBehalf.php', 'app/Auth/ActingSessions.php', 'app/Auth/ClientMembership.php', 'app/Payments/SavedPayableOrders.php', 'app/Orders/StaffOrderReader.php', 'app/Reports/StaffReportReader.php', 'app/Audit/ActivityLog.php', 'app/Shipping/ShipStationOrderLookup.php', 'app/Returns/StaffReturnReader.php', 'app/Reports/StaffInboxReader.php']],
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
        // Returns an empty query (`whereKey(0)`) while no contract is chosen: it reads no contract row.
        'app/Filament/Concerns/ListsRecycleBin.php',
    ];

    /*
     * Any static call on the Contract model (query, find, firstWhere, pluck, orderBy, findMany,
     * withTrashed, ...), by short name, fully qualified name or an aliased import. `Contract::class`
     * is not a lookup.
     */
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Filament/Staff', 'app/Filament/Concerns', 'app/Lunar/Staff']),
        function (string $code, string $path) use ($allowed): bool {
            if (in_array($path, $allowed, true)) {
                return false;
            }

            $names = ['Contract', '\\\\?App\\\\Models\\\\Contract'];

            if (preg_match_all('/^use\\s+App\\\\Models\\\\Contract\\s+as\\s+(\\w+)\\s*;/m', $code, $aliases) > 0) {
                $names = [...$names, ...$aliases[1]];
            }

            $calls = '/(?<![\\w\\\\])(?:'.implode('|', $names).')::(?!class\\b)\\w+\\s*\\(/';

            return preg_match($calls, $code) === 1;
        },
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($found)->toBe([]);
});

it('catches every kind of raw Contract call the staff-screen rule is meant to refuse', function () {
    $calls = '/(?<![\\w\\\\])(?:Contract|\\\\?App\\\\Models\\\\Contract)::(?!class\\b)\\w+\\s*\\(/';

    foreach (['Contract::query()', 'Contract::firstWhere(1)', 'Contract::pluck(1)', 'Contract::orderBy(1)', 'Contract::findMany(1)', 'Contract::withTrashed()', '\\App\\Models\\Contract::find(1)', 'App\\Models\\Contract::all()'] as $code) {
        expect(preg_match($calls, $code))->toBe(1, $code);
    }

    expect(preg_match($calls, 'Contract::class'))->toBe(0)->and(preg_match($calls, 'StaffContract::find(1)'))->toBe(0);
});
