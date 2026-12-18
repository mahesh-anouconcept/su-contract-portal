<?php

/*
 * Lead-reviewed raw SQL: Allowances. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_10_090000_create_allowances.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): allowance CHECK constraints, partial unique indexes, the add-only and reversal triggers. No user input.'],
        ['DB::unprepared("revoke update, delete, truncate on allowance_entries from {$quoted};");', 'Revokes writes on the ledger from the app role. Role name comes from config, quoted by the query grammar.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): drops the trigger functions. No user input.'],
    ],
    'database/migrations/2026_12_16_090100_drop_allowance_settings.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): recreates the allowance_settings CHECK constraints. No user input.'],
    ],
    'database/migrations/2026_12_17_090000_add_money_allowance_and_over_limit.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): money group and amount CHECKs, the one-money-group index, the over-limit CHECK, the ledger sign CHECK and the reversal and line-unit trigger functions. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): puts the ledger sign CHECK back and drops the money constraints. No user input.'],
    ],
    'database/migrations/2026_12_17_100000_tighten_allowance_entry_amounts.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): the per-account cover index and the trigger that fixes an entry to one unit (items) or the line\'s unit price (money). No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): drops that trigger and puts the cover index back. No user input.'],
    ],
];
