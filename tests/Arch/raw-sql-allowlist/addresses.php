<?php

/*
 * Lead-reviewed raw SQL: Addresses: suggestions and people's addresses. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'app/Support/AddressSuggestions.php' => [
        ['DB::select("select set_config(\'statement_timeout\', ?, true)", [(string) self::TIME_BUDGET_MS]);', 'Static statement with a bound parameter: a transaction-local time budget for the public-data address search.'],
    ],
    'database/migrations/2026_12_10_140000_create_person_addresses_table.php' => [
        ['DB::statement("alter table person_addresses add constraint person_addresses_valid check (state in (\'ACT\',\'NSW\',\'NT\',\'QLD\',\'SA\',\'TAS\',\'VIC\',\'WA\') and postcode ~ \'^[0-9]{4}$\' and country = \'AU\')");', 'Static PostgreSQL CHECK: a valid Australian state, four-digit postcode and country.'],
        ['DB::statement(\'create unique index person_addresses_one_default on person_addresses (membership_id) where is_default\');', 'Static PostgreSQL partial unique index: one default address per person. The schema builder has no partial indexes.'],
    ],
];
