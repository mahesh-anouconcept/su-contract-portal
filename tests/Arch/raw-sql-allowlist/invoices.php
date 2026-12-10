<?php

/*
 * Lead-reviewed raw SQL: Task 15, employer invoices. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 */
return [
    'database/migrations/2026_12_13_090000_create_invoices_tables.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): CHECK constraints, the one-draft-per-day index, and the triggers that lock a sent invoice, keep payments add-only and refuse deletes. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes those triggers and functions. No user input.'],
    ],
];
