<?php

return [
    'database/migrations/2026_12_23_090000_add_stock_integrity.php' => [
        ['DB::unprepared(<<<SQL', 'Static DDL in up(): adds the stock >= 0 and 0 <= stock_held <= quantity checks. The only interpolation is the configured table prefix. No user input.'],
        ['DB::unprepared(<<<SQL', 'Static DDL in down(): drops those two checks. The only interpolation is the configured table prefix. No user input.'],
    ],
];
