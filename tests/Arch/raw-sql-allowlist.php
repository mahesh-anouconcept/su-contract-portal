<?php

/*
 * Lead-reviewed raw SQL. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries.
 */
return [
    'app/Models/Concerns/AuditedWrites.php' => [
        ['return $this->getConnection()->transaction(function () use ($options): bool {', 'Connection used only to open a transaction around save and its audit row.'],
        ['return $this->getConnection()->transaction(function (): ?bool {', 'Connection used only to open a transaction around delete and its audit row.'],
        ['return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrement($column, $amount, $extra, $method));', 'Transaction around increment/decrement and its audit row.'],
        ['return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrementEach($columns, $extra, $method));', 'Transaction around incrementEach/decrementEach and its audit row.'],
    ],
    'app/Audit/AuditChain.php' => [
        ['$connection = $audit->getConnection();', 'Needed to check the transaction level and lock the chain head on the audit connection.'],
        ['$connection = (new Audit)->getConnection();', 'Audit connection for the verification snapshot.'],
        ["\$connection->statement('set transaction isolation level repeatable read, read only');", 'Static statement: verification reads rows and head from one consistent, read-only snapshot.'],
        ["\$head = (new Audit)->getConnection()->table('audit_chain_head')->where('id', 1)->value('hash');", 'Query builder read of the chain head on the audit connection. No raw SQL.'],
    ],
    'database/migrations/2026_12_09_080200_create_audits_table.php' => [
        ["DB::connection(\$connection)->table('audit_chain_head')->insert(['id' => 1, 'hash' => '']);", 'Query builder insert of the single chain head row. No raw SQL.'],
    ],
    'database/migrations/2026_12_09_080300_make_audits_append_only.php' => [
        ["DB::unprepared(<<<'SQL'", 'Static DDL in up(): append-only trigger function and triggers. No user input.'],
        ["DB::unprepared(<<<'SQL'", 'Static DDL in down(): removes the triggers and function. No user input.'],
        ["if (DB::scalar('select count(*) from pg_roles where rolname = ?', [\$role]) === 0) {", 'Checks the configured app role exists. Bound parameter.'],
        ['DB::unprepared(<<<SQL', 'Grants for the app role. Role name comes from config, quoted by the query grammar.'],
    ],
    'database/migrations/2026_12_09_082724_scope_lunar_customer_groups_and_prices.php' => [
        ["DB::statement(\"alter table lunar_prices add constraint lunar_prices_catalogue_check check (min_quantity = 1 and priceable_type = 'product_variant' and price >= 0 and compare_price >= 0)\");", 'Static PostgreSQL CHECK limits prices to single-unit variant pricing in non-negative cents.'],
        ["DB::statement('alter table lunar_customer_groups add constraint lunar_groups_no_default_check check (not \"default\")');", 'Static PostgreSQL CHECK prevents a contract customer group from becoming a default.'],
        ["DB::statement('alter table lunar_prices drop constraint lunar_prices_catalogue_check');", 'Drops the single-unit variant pricing CHECK on rollback.'],
        ["DB::statement('alter table lunar_customer_groups drop constraint lunar_groups_no_default_check');", 'Drops the default-group CHECK on rollback.'],
    ],
    'database/migrations/2026_12_09_120100_create_staff_invitations_table.php' => [
        ["DB::statement('create unique index staff_invitations_one_active on staff_invitations (staff_id) where used_at is null and revoked_at is null');", 'Static PostgreSQL partial unique index: at most one active (unused, unrevoked) invitation per invitee. The schema builder has no partial indexes.'],
    ],
    'app/Auth/SuperAdminFloor.php' => [
        ["DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);", 'Static PostgreSQL advisory lock with a bound constant key: every path that lowers the super admin count runs one at a time until its transaction ends. Eloquent has no advisory locks.'],
    ],
    'app/Auth/StaffRoles.php' => [
        ["DB::select(\"select set_config('app.staff_roles_write', 'on', true)\");", 'Static statement: switches on the transaction-local flag that the pivot-table triggers require, only around the audited role write.'],
        ["DB::select(\"select set_config('app.staff_roles_write', 'off', true)\");", 'Static statement: switches the transaction-local flag off again after the audited role write.'],
    ],
    'database/migrations/2026_12_09_130000_add_staff_roles.php' => [
        ["DB::statement('create unique index staff_restore_grants_one_active on staff_restore_grants (staff_id) where revoked_at is null');", 'Static PostgreSQL partial unique index: at most one active restore grant per person. The schema builder has no partial indexes.'],
        ["DB::unprepared(<<<'SQL'", 'Static DDL in up(): trigger function and triggers that refuse pivot writes outside StaffRoles. No user input.'],
        ["DB::unprepared(<<<'SQL'", 'Static DDL in down(): removes those triggers and the function. No user input.'],
    ],
    'app/Auth/RestoreGrants.php' => [
        ["DB::select(\"select set_config('app.restore_grants_write', 'on', true)\");", 'Static statement: switches on the transaction-local flag the restore-grant triggers require, only around the guarded grant write.'],
        ["DB::select(\"select set_config('app.restore_grants_write', 'off', true)\");", 'Static statement: switches that flag off again after the grant write.'],
    ],
    'database/migrations/2026_12_09_165253_harden_staff_roles.php' => [
        ['DB::unprepared(<<<SQL', 'DDL in up(): floor, reserved-name and restore-grant triggers. Interpolates only code constants (SuperAdminFloor::LOCK_KEY and MINIMUM, integers) and LunarPanelServiceProvider::RESERVED_ABILITIES, each quoted with PDO::quote. No user input.'],
        ["DB::unprepared(<<<'SQL'", 'Static DDL in down(): removes those triggers and functions. No user input.'],
    ],
    'tests/Feature/Catalogue/CatalogueMigrationsTest.php' => [
        ["DB::statement('create schema catalogue_upgrade');", 'Creates a synthetic schema in the isolated test database inside a transaction that rolls back.'],
    ],
    'database/migrations/2026_12_09_210637_create_client_access.php' => [
        ["DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))');", 'Static DDL: role names unique per contract, case-insensitive.'],
        ["DB::statement('alter table client_roles add constraint client_roles_level_range check (level between 1 and 99)');", 'Static DDL: role levels stay between 1 and 99.'],
        ["DB::statement('alter table contract_user add constraint contract_user_role_or_main_admin check (is_main_admin or client_role_id is not null)');", 'Static DDL: every membership has a role unless it is the main admin.'],
        ["DB::statement('alter table contract_user add constraint contract_user_restore_main_admin_only check (not can_restore or is_main_admin)');", 'Static DDL: only the main admin can hold the client restore permission.'],
        ["DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null');", 'Static DDL: one active main admin per contract.'],
        ["DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null');", 'Static DDL: at most one active invitation per membership.'],
    ],
    'database/migrations/2026_12_09_235103_scope_lunar_carts_and_lines.php' => [
        ["DB::statement('create unique index lunar_carts_one_open_per_member on lunar_carts (membership_id) where completed_at is null and deleted_at is null');", 'Static PostgreSQL partial unique index: one open cart per contract member. The schema builder has no partial indexes.'],
        ["DB::statement('alter table lunar_carts add constraint lunar_carts_member_only_check check (user_id is null and customer_id is null and merged_id is null and coupon_code is null)');", 'Static PostgreSQL CHECK: carts are owned by a membership only, with no Lunar user, customer, merge or coupon.'],
        ["DB::statement(\"alter table lunar_cart_lines add constraint lunar_cart_lines_variant_check check (purchasable_type = 'product_variant' and quantity >= 1)\");", 'Static PostgreSQL CHECK: cart lines hold at least one product variant.'],
        ["DB::statement('alter table lunar_cart_lines drop constraint lunar_cart_lines_variant_check');", 'Drops the cart line CHECK on rollback.'],
        ["DB::statement('alter table lunar_carts drop constraint lunar_carts_member_only_check');", 'Drops the member-only cart CHECK on rollback.'],
        ["DB::statement('drop index lunar_carts_one_open_per_member');", 'Drops the one-open-cart index on rollback.'],
    ],
    'database/migrations/2026_12_10_090000_add_recycle_bin_soft_deletes.php' => [
        ["DB::statement('drop index client_roles_name_per_contract');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name)) where deleted_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index contract_user_one_per_person on contract_user (user_id) where deleted_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index contract_user_one_main_admin');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null and deleted_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index user_invitations_one_active');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null and deleted_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index user_invitations_one_active');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index contract_user_one_main_admin');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index contract_user_one_per_person');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('drop index client_roles_name_per_contract');", 'Static DDL: partial unique index for soft deletes. No user input.'],
        ["DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))');", 'Static DDL: partial unique index for soft deletes. No user input.'],
    ],
];
