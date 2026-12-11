<?php

/*
 * Lead-reviewed raw SQL: Leavers (Task 11C). Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_14_090000_add_leaver_fields_to_contract_user.php' => [
        ['DB::statement(\'alter table contract_user add constraint contract_user_left_needs_deactivation check (left_on is null or deactivated_at is not null)\');', 'Static DDL: check constraint. No user input.'],
        ['DB::statement("alter table contract_user add constraint contract_user_left_by_matches check ((left_on is null) = (left_by_type is null) and (left_by_type is null or left_by_type in (\'client\', \'staff\')))");', 'Static DDL: check constraint. No user input.'],
        ['DB::statement(\'alter table contract_user add constraint contract_user_removed_needs_left check (personal_data_removed_at is null or left_on is not null)\');', 'Static DDL: check constraint. No user input.'],
        ['DB::statement(\'create index contract_user_left_on on contract_user (contract_id, left_on) where left_on is not null\');', 'Static DDL: partial index for the daily purge. No user input.'],
        ['DB::statement(\'drop index contract_user_left_on\');', 'Static DDL, rollback. No user input.'],
        ['DB::statement(\'alter table contract_user drop constraint contract_user_removed_needs_left\');', 'Static DDL, rollback. No user input.'],
        ['DB::statement(\'alter table contract_user drop constraint contract_user_left_by_matches\');', 'Static DDL, rollback. No user input.'],
        ['DB::statement(\'alter table contract_user drop constraint contract_user_left_needs_deactivation\');', 'Static DDL, rollback. No user input.'],
    ],
];
