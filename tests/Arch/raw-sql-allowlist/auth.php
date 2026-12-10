<?php

/*
 * Lead-reviewed raw SQL: Staff roles, invitations and client access. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'database/migrations/2026_12_09_120100_create_staff_invitations_table.php' => [
        ['DB::statement(\'create unique index staff_invitations_one_active on staff_invitations (staff_id) where used_at is null and revoked_at is null\');', 'Static PostgreSQL partial unique index: at most one active (unused, unrevoked) invitation per invitee. The schema builder has no partial indexes.'],
    ],
    'app/Auth/SuperAdminFloor.php' => [
        ['DB::select(\'select pg_advisory_xact_lock(?)\', [self::LOCK_KEY]);', 'Static PostgreSQL advisory lock with a bound constant key: every path that lowers the super admin count runs one at a time until its transaction ends. Eloquent has no advisory locks.'],
    ],
    'app/Auth/StaffRoles.php' => [
        ['DB::select("select set_config(\'app.staff_roles_write\', \'on\', true)");', 'Static statement: switches on the transaction-local flag that the pivot-table triggers require, only around the audited role write.'],
        ['DB::select("select set_config(\'app.staff_roles_write\', \'off\', true)");', 'Static statement: switches the transaction-local flag off again after the audited role write.'],
    ],
    'database/migrations/2026_12_09_130000_add_staff_roles.php' => [
        ['DB::statement(\'create unique index staff_restore_grants_one_active on staff_restore_grants (staff_id) where revoked_at is null\');', 'Static PostgreSQL partial unique index: at most one active restore grant per person. The schema builder has no partial indexes.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): trigger function and triggers that refuse pivot writes outside StaffRoles. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes those triggers and the function. No user input.'],
    ],
    'app/Auth/RestoreGrants.php' => [
        ['DB::select("select set_config(\'app.restore_grants_write\', \'on\', true)");', 'Static statement: switches on the transaction-local flag the restore-grant triggers require, only around the guarded grant write.'],
        ['DB::select("select set_config(\'app.restore_grants_write\', \'off\', true)");', 'Static statement: switches that flag off again after the grant write.'],
    ],
    'database/migrations/2026_12_09_165253_harden_staff_roles.php' => [
        ['DB::unprepared(<<<SQL', 'DDL in up(): floor, reserved-name and restore-grant triggers. Interpolates only code constants (SuperAdminFloor::LOCK_KEY and MINIMUM, integers) and LunarPanelServiceProvider::RESERVED_ABILITIES, each quoted with PDO::quote. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes those triggers and functions. No user input.'],
    ],
    'database/migrations/2026_12_09_210637_create_client_access.php' => [
        ['DB::statement(\'create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))\');', 'Static DDL: role names unique per contract, case-insensitive.'],
        ['DB::statement(\'alter table client_roles add constraint client_roles_level_range check (level between 1 and 99)\');', 'Static DDL: role levels stay between 1 and 99.'],
        ['DB::statement(\'alter table contract_user add constraint contract_user_role_or_main_admin check (is_main_admin or client_role_id is not null)\');', 'Static DDL: every membership has a role unless it is the main admin.'],
        ['DB::statement(\'alter table contract_user add constraint contract_user_restore_main_admin_only check (not can_restore or is_main_admin)\');', 'Static DDL: only the main admin can hold the client restore permission.'],
        ['DB::statement(\'create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null\');', 'Static DDL: one active main admin per contract.'],
        ['DB::statement(\'create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null\');', 'Static DDL: at most one active invitation per membership.'],
    ],
];
