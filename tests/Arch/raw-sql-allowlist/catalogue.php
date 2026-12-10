<?php

/*
 * Lead-reviewed raw SQL: Catalogue, prices and stock. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'tests/Feature/Catalogue/CatalogueMigrationsTest.php' => [
        ['DB::statement(\'create schema catalogue_upgrade\');', 'Creates a synthetic schema in the isolated test database inside a transaction that rolls back.'],
    ],
    'database/migrations/2026_12_09_082724_scope_lunar_customer_groups_and_prices.php' => [
        ['DB::statement("alter table lunar_prices add constraint lunar_prices_catalogue_check check (min_quantity = 1 and priceable_type = \'product_variant\' and price >= 0 and compare_price >= 0)");', 'Static PostgreSQL CHECK limits prices to single-unit variant pricing in non-negative cents.'],
        ['DB::statement(\'alter table lunar_customer_groups add constraint lunar_groups_no_default_check check (not "default")\');', 'Static PostgreSQL CHECK prevents a contract customer group from becoming a default.'],
        ['DB::statement(\'alter table lunar_prices drop constraint lunar_prices_catalogue_check\');', 'Drops the single-unit variant pricing CHECK on rollback.'],
        ['DB::statement(\'alter table lunar_customer_groups drop constraint lunar_groups_no_default_check\');', 'Drops the default-group CHECK on rollback.'],
    ],
    'database/migrations/2026_12_10_090000_create_stock_movements.php' => [
        ['DB::unprepared("revoke update, delete, truncate on stock_movements from {$quoted}");', 'Revokes UPDATE, DELETE and TRUNCATE on stock movements from the app role. Role name comes from config, quoted by the query grammar.'],
    ],
];
