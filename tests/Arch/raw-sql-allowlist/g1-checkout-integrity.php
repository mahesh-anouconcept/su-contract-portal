<?php

return [
    'database/migrations/2026_12_23_090000_add_stock_integrity.php' => [
        ['DB::unprepared(<<<SQL', 'Static DDL in up(): clamps stock at 0 and adds the stock >= 0 and stock_held <= quantity checks. The only interpolation is the configured table prefix. No user input.'],
        ['DB::unprepared(<<<SQL', 'Static DDL in down(): drops those two checks. The only interpolation is the configured table prefix. No user input.'],
    ],
];
