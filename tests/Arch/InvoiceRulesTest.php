<?php

/*
 * Task 15: invoices are money records. They are written only by App\Invoicing, through models (every
 * change audited), inside the contract scope.
 */

it('lifts no contract scope in app/Invoicing', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Invoicing']),
        fn (string $code) => preg_match('/withoutGlobalScopes?\s*\(/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

it('keeps bulk and query-builder writes out of app/Invoicing (every change is audited per model)', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Invoicing']),
        fn (string $code) => preg_match('/DB::table\s*\(|->(insert|update|upsert|truncate|increment|decrement)\s*\(|\)\s*->\s*delete\s*\(/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

it('does not read the browser’s money: nothing in app/Invoicing reads the request', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app/Invoicing']),
        fn (string $code) => preg_match('/(?<![>\w:$])(?<!function )request\s*\(|Illuminate\\\\Http\\\\Request|\$_(GET|POST|REQUEST)/', $code) === 1,
    ));

    expect($found)->toBe([]);
});

it('creates invoices, lines, payments, write-offs and numbers only inside app/Invoicing', function () {
    foreach (['new Invoice', 'new InvoiceLine', 'new InvoicePayment', 'new InvoiceWriteOff', 'new InvoiceCounter', 'new BusinessDetails'] as $needle) {
        $found = array_keys(array_filter(
            projectPhpFiles(['app']),
            fn (string $code, string $path) => preg_match('/'.preg_quote($needle, '/').'\b(?!\w)/', $code) === 1 && ! str_starts_with($path, 'app/Invoicing/'),
            ARRAY_FILTER_USE_BOTH,
        ));

        expect($found)->toBe([], $needle);
    }
});

it('writes an invoice’s status only in app/Invoicing', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app']),
        fn (string $code, string $path) => preg_match('/[\'"]status[\'"]\s*=>\s*Invoice::(DRAFT|SENT|VOID|DISCARDED|ISSUED)/', $code) === 1 && ! str_starts_with($path, 'app/Invoicing/'),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($found)->toBe([]);
});

it('uses escaped output only in the invoice views', function () {
    foreach (['resources/views/invoices/pdf.blade.php', 'resources/views/filament/staff/pages/invoice-record.blade.php', 'resources/views/filament/staff/pages/business-details.blade.php'] as $view) {
        expect(file_get_contents(dirname(__DIR__, 2).'/'.$view))->not->toContain('{!!');
    }
});
