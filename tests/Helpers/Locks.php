<?php

use Illuminate\Support\Facades\DB;

/*
 * Lock-order test helpers (G1, G2): the row-lock statements a callback takes, in order of first lock.
 */

const LOCK_LABELS = [
    'lunar_products' => 'product', 'audit_chain_head' => 'head', 'lunar_product_variants' => 'variants',
    'allowance_accounts' => 'accounts', 'contract_user' => 'people', 'order_details' => 'order', 'contracts' => 'contract',
];

/**
 * The first position of each kind of row lock a callback takes, in order.
 *
 * @return list<string> labels in order of first lock
 */
function locksTaken(Closure $callback): array
{
    $seen = [];
    DB::listen(function ($query) use (&$seen) {
        $sql = strtolower($query->sql);

        if (! str_contains($sql, ' for update') && ! str_contains($sql, ' for no key update') && ! str_contains($sql, ' for share')) {
            return;
        }

        if (preg_match('/from "(\w+)"/', $sql, $table) === 1 && isset(LOCK_LABELS[$table[1]])) {
            $seen[] = LOCK_LABELS[$table[1]];
        }
    });
    $callback();

    return array_values(array_unique($seen));
}

/** Asserts the labels appear in this order (others may appear between). */
function expectLockOrder(array $taken, array $expected): void
{
    $positions = array_map(fn (string $label) => array_search($label, $taken, true), $expected);

    expect($positions)->each->not->toBeFalse();
    expect($positions)->toBe(collect($positions)->sort()->values()->all(), 'locks taken in the order '.implode(', ', $taken));
}
