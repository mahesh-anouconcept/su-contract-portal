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
];
