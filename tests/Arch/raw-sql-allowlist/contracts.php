<?php

/*
 * Lead-reviewed raw SQL: Contracts: entry keys, branding, versions and parts. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_29_090000_create_contract_templates_table.php' => [
        ['DB::statement(\'create unique index contract_templates_name_unique on contract_templates (lower(name)) where deleted_at is null\');', 'Static PostgreSQL partial unique index: a template name is unique among kept templates, whatever the capitals (a deleted one frees its name).'],
    ],
    'database/migrations/2026_12_17_090000_add_slug_to_contracts.php' => [
        ['DB::statement("alter table contracts add constraint contracts_slug_format check (slug ~ \'^[a-z0-9]+(-[a-z0-9]+)*$\' and slug ~ \'[a-z]\')");', 'Static PostgreSQL CHECK: a contract slug is lower-case words joined by single hyphens and holds a letter (never an old numeric id).'],
        ['DB::statement(\'alter table contracts drop constraint contracts_slug_format\');', 'Drops the slug CHECK on rollback.'],
    ],
    'database/migrations/2026_12_10_170000_add_entry_key_to_contracts.php' => [
        ['DB::statement("alter table contracts add constraint contracts_entry_key_format check (entry_key is null or entry_key ~ \'^[A-Za-z0-9]{24}$\')");', 'Static PostgreSQL CHECK: the sign-in entry key is 24 letters and digits.'],
        ['DB::statement(\'alter table contracts drop constraint contracts_entry_key_format\');', 'Drops the entry key CHECK on rollback.'],
    ],
    'database/migrations/2026_12_10_160000_add_branding_to_contracts.php' => [
        ['DB::statement("alter table contracts add constraint contracts_brand_colours_hex check ((brand_primary is null or brand_primary ~ \'^#[0-9A-Fa-f]{6}$\') and (brand_accent is null or brand_accent ~ \'^#[0-9A-Fa-f]{6}$\'))");', 'Static PostgreSQL CHECK: brand colours are exactly #RRGGBB.'],
        ['DB::statement("alter table contracts add constraint contracts_brand_logo_path_safe check (brand_logo_path is null or brand_logo_path ~ \'^brand/[0-9a-f]{40}\\\\.png$\')");', 'Static PostgreSQL CHECK: the logo path is one of our random brand/<hex>.png names.'],
        ['DB::statement(\'alter table contracts drop constraint contracts_brand_logo_path_safe\');', 'Drops the logo path CHECK on rollback.'],
        ['DB::statement(\'alter table contracts drop constraint contracts_brand_colours_hex\');', 'Drops the colour CHECK on rollback.'],
    ],
    'database/migrations/2026_12_10_113000_add_delivery_addresses_to_accounts.php' => [
        ['DB::statement("alter table accounts add constraint accounts_address_complete check ((address_line_one is null and address_suburb is null and address_state is null and address_postcode is null and address_recipient is null) or (address_line_one is not null and address_suburb is not null and address_state in (\'ACT\',\'NSW\',\'NT\',\'QLD\',\'SA\',\'TAS\',\'VIC\',\'WA\') and address_postcode ~ \'^[0-9]{4}$\' and address_recipient is not null))");', 'Static PostgreSQL CHECK: an account address is complete (recipient, line one, suburb, Australian state, four-digit postcode) or absent.'],
        ['DB::statement(\'alter table accounts drop constraint accounts_address_complete\');', 'Drops the address CHECK on rollback.'],
    ],
    'database/migrations/2026_12_10_113100_create_contract_versions_table.php' => [
        ['DB::statement("alter table contract_versions add constraint contract_versions_allowance_mode check (allowance_mode in (\'next_reset\', \'apply_now\') and number >= 1)");', 'Static PostgreSQL CHECK: known allowance modes and version numbers from 1.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): append-only trigger function and triggers on contract_versions. No user input.'],
        ['DB::unprepared("revoke update, delete, truncate on contract_versions from {$quoted};");', 'Revokes writes on versions from the app role. Role name comes from config, quoted by the query grammar.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes the triggers and function. No user input.'],
    ],
    'database/migrations/2026_12_10_160000_create_contract_parts.php' => [
        ['DB::statement("alter table contract_parts add constraint contract_parts_part check (part in (\'basic_info\', \'people_accounts\', \'client_access\', \'products_prices\', \'ordering\', \'payments\', \'delivery\', \'returns\', \'invoices\') and jsonb_typeof(blocks) = \'array\' and jsonb_array_length(blocks) <= 20)");', 'Static PostgreSQL CHECK: a known part name, and blocks held as a list of at most 20.'],
        ['DB::statement(\'create index contracts_name_lower_index on contracts (lower(name))\');', 'Static PostgreSQL expression index for the contracts list search. The schema builder has no expression indexes.'],
        ['DB::statement(\'drop index if exists contracts_name_lower_index\');', 'Drops the name index on rollback.'],
    ],
    'database/migrations/2026_12_25_090100_create_library_block_versions_table.php' => [
        ['DB::statement(\'alter table library_block_versions add constraint library_block_versions_number check (number >= 1)\');', 'Static PostgreSQL CHECK: library block version numbers from 1.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): append-only trigger function and triggers on library_block_versions. No user input.'],
        ['DB::unprepared("revoke update, delete, truncate on library_block_versions from {$quoted};");', 'Revokes writes on library versions from the app role. Role name comes from config, quoted by the query grammar.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes the triggers and function. No user input.'],
    ],
];
