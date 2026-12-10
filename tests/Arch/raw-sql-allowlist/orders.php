<?php

/*
 * Lead-reviewed raw SQL: Carts, orders, approvals and payments. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_11_090000_scope_lunar_orders.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): CHECK constraints and the allowance line-unit trigger. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes them. No user input.'],
    ],
    'database/migrations/2026_12_09_235103_scope_lunar_carts_and_lines.php' => [
        ['DB::statement(\'create unique index lunar_carts_one_open_per_member on lunar_carts (membership_id) where completed_at is null and deleted_at is null\');', 'Static PostgreSQL partial unique index: one open cart per contract member. The schema builder has no partial indexes.'],
        ['DB::statement(\'alter table lunar_carts add constraint lunar_carts_member_only_check check (user_id is null and customer_id is null and merged_id is null and coupon_code is null)\');', 'Static PostgreSQL CHECK: carts are owned by a membership only, with no Lunar user, customer, merge or coupon.'],
        ['DB::statement("alter table lunar_cart_lines add constraint lunar_cart_lines_variant_check check (purchasable_type = \'product_variant\' and quantity >= 1)");', 'Static PostgreSQL CHECK: cart lines hold at least one product variant.'],
        ['DB::statement(\'alter table lunar_cart_lines drop constraint lunar_cart_lines_variant_check\');', 'Drops the cart line CHECK on rollback.'],
        ['DB::statement(\'alter table lunar_carts drop constraint lunar_carts_member_only_check\');', 'Drops the member-only cart CHECK on rollback.'],
        ['DB::statement(\'drop index lunar_carts_one_open_per_member\');', 'Drops the one-open-cart index on rollback.'],
    ],
    'database/migrations/2026_12_10_113200_create_order_details_table.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): triggers that keep an order on its pinned version and refuse deletes and TRUNCATE. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes those triggers and functions. No user input.'],
    ],
    'database/migrations/2026_12_10_150000_create_payer_approvals.php' => [
        ['DB::unprepared(<<<SQL', 'Static DDL in up(): CHECK constraints and the add-only trigger on order_state_changes. The only interpolation is the migration\'s own constant list of order states.'],
        ['DB::unprepared("revoke update, delete, truncate on order_state_changes from {$quoted};");', 'Revokes writes on the order state log from the app role. Role name comes from config, quoted by the query grammar.'],
        ['DB::unprepared(\'drop trigger if exists order_details_state_moves on order_details; drop function if exists order_details_check_state();\');', 'Static DDL in down(): drops the state-move trigger. No user input.'],
        ['DB::unprepared(\'drop function if exists order_state_changes_append_only();\');', 'Static DDL in down(): drops the trigger function. No user input.'],
    ],
    'database/migrations/2026_12_11_100000_wire_payments_to_orders.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): trigger that keeps a line\'s refund requests at or below what was paid. No user input.'],
        ['DB::unprepared(\'drop trigger if exists refund_requests_cap on refund_requests; drop function if exists refund_requests_check_cap();\');', 'Static DDL in down(): removes the trigger and function. No user input.'],
    ],
    'database/migrations/2026_12_10_100000_guard_stripe_events.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): trigger allowing only received to outcome on stripe_events. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes the trigger and function. No user input.'],
    ],
];
