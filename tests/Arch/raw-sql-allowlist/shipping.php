<?php

/*
 * Lead-reviewed raw SQL: Task 16A shipping. Format as in orders.php.
 */
return [
    'database/migrations/2026_12_13_100100_add_cancelled_units_to_order_lines.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): the order line count check now includes cancelled units. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): puts the old count check back. No user input.'],
        ['DB::unprepared(<<<SQL', 'Static DDL: replaces the order state-move function. The only interpolation is this migration\'s own constant list of moves.'],
    ],
];
