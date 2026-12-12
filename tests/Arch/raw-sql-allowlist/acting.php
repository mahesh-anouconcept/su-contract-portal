<?php

/*
 * Lead-reviewed raw SQL: Act on behalf (R7). Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_20_090000_create_act_on_behalf_sessions.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static PostgreSQL DDL: a partial unique index (one open session per staff member) and check constraints (reason length, end fields set together). The schema builder has neither. No input is interpolated.'],
    ],
];
