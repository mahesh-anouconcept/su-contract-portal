<?php

/*
 * Lead-reviewed raw SQL: Recycle bin. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_10_090000_add_recycle_bin_soft_deletes.php' => [
        ['DB::statement(\'drop index client_roles_name_per_contract\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name)) where deleted_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index contract_user_one_per_person on contract_user (user_id) where deleted_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index contract_user_one_main_admin\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null and deleted_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index user_invitations_one_active\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null and deleted_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index user_invitations_one_active\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index contract_user_one_main_admin\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index contract_user_one_per_person\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index client_roles_name_per_contract\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
    ],
    'database/migrations/2026_12_12_100000_add_soft_deletes_to_person_addresses.php' => [
        ['DB::statement(\'drop index person_addresses_one_default\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index person_addresses_one_default on person_addresses (membership_id) where is_default and deleted_at is null\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'drop index person_addresses_one_default\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
        ['DB::statement(\'create unique index person_addresses_one_default on person_addresses (membership_id) where is_default\');', 'Static DDL: partial unique index for soft deletes. No user input.'],
    ],
];
