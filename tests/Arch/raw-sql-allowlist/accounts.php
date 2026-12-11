<?php

/*
 * Lead-reviewed raw SQL: Accounts. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_15_090000_one_head_office_per_contract.php' => [
        ['DB::statement(\'create unique index accounts_one_head_office_per_contract on accounts (contract_id) where parent_id is null and deleted_at is null\');', 'Static PostgreSQL partial unique index: one live head office per contract. The schema builder has no partial indexes.'],
        ['DB::statement(\'drop index if exists accounts_one_head_office_per_contract\');', 'Static statement that drops the index above on rollback.'],
    ],
];
