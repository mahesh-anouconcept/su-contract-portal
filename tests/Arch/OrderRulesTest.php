<?php

/*
 * Task 12B: the order's money and state move only through their services.
 */

it('writes an order’s state only in OrderStates', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app']),
        fn (string $code, string $path) => preg_match('/[\'"]state[\'"]\s*=>\s*(\$to\b|OrderState::[A-Z])|->state\s*=[^=>]|forceFill\(\[[^\]]*[\'"]state[\'"]/', $code) === 1 && $path !== 'app/Orders/OrderStates.php',
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($found)->toBe([]);
});

it('creates approval steps, refund requests and state changes only in their own service', function () {
    $owners = [
        'new OrderApproval' => 'app/Orders/OrderApprovals.php',
        'new RefundRequest' => 'app/Orders/RefundRequests.php',
        'new OrderStateChange' => 'app/Orders/OrderStates.php',
    ];

    foreach ($owners as $needle => $owner) {
        $found = array_keys(array_filter(
            projectPhpFiles(['app']),
            fn (string $code, string $path) => preg_match('/'.preg_quote($needle, '/').'\b(?!\w)/', $code) === 1 && $path !== $owner,
            ARRAY_FILTER_USE_BOTH,
        ));

        expect($found)->toBe([], $needle);
    }
});

it('keeps bulk and query-builder writes out of the order code (every change is audited per model)', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Orders']),
        fn (string $code) => preg_match('/DB::table\s*\(|->(insert|update|delete|upsert|truncate|increment|decrement)\s*\(/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

it('does not use the money of the browser: nothing in app/Orders reads the request', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Orders']),
        fn (string $code) => preg_match('/(?<![>\w:$])(?<!function )request\s*\(|Illuminate\\\\Http\\\\Request|\$_(GET|POST|REQUEST)/', $code) === 1,
    ));

    expect($found)->toBe([]);
});
