<?php

/*
 * Lead-reviewed raw SQL: Task 16B-1 returns. Format as in orders.php.
 */
return [
    'database/migrations/2026_12_15_100000_create_order_returns.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): return checks, the return status-move trigger, and the order line check (returned never above shipped on a product line). No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): puts the old line check back and drops the trigger. No user input.'],
    ],
];
