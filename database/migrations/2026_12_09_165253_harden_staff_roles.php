<?php

use App\Auth\SuperAdminFloor;
use App\Lunar\LunarPanelServiceProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 4A, Codex review round 1: the database itself refuses writes that would get around the
 * staff role rules, whichever code path makes them (Eloquent, the query builder or raw SQL).
 * - One staff-access advisory lock (SuperAdminFloor::LOCK_KEY) serialises every change to who
 *   counts as an active super admin: any change to a staff member's activation, deactivation,
 *   deletion or app MFA, and any change to a super_admin role assignment. The app takes the same
 *   lock first in every such transaction; these triggers take it too, so no path can skip it.
 * - The two-super-admin floor: under that lock, a change that would leave fewer than two other
 *   active super admins is refused. The check reads fresh data after the lock is held.
 * - The super_admin role can't be renamed, moved to another guard or deleted.
 * - No permission can be stored or renamed under a reserved ability name (Spatie's Gate::before
 *   would grant it).
 * - Restore grants change only through App\Auth\RestoreGrants, which sets a transaction-local flag.
 * - `lunar_staff.session_version`: stored in the session at sign-in; deactivation advances it, so every
 *   older session is signed out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->unsignedInteger('session_version')->default(0);
        });

        $lock = SuperAdminFloor::LOCK_KEY;
        $minimum = SuperAdminFloor::MINIMUM;
        $reserved = collect(LunarPanelServiceProvider::RESERVED_ABILITIES)
            ->map(fn (string $name): string => DB::getPdo()->quote($name))->implode(', ');

        DB::unprepared(<<<SQL
            create or replace function staff_is_active(s lunar_staff) returns boolean language sql volatile as \$\$
                select s.activated_at is not null and s.deactivated_at is null and s.deleted_at is null
                    and coalesce(s.app_authentication_secret, '') <> ''
            \$\$;

            create or replace function staff_holds_super_admin(staff_id bigint) returns boolean language sql volatile as \$\$
                select exists (
                    select 1 from model_has_roles m join roles r on r.id = m.role_id
                    where m.model_id = staff_id and m.model_type = 'staff'
                        and r.name = 'super_admin' and r.guard_name = 'staff'
                )
            \$\$;

            create or replace function assert_super_admin_floor(losing_id bigint) returns void language plpgsql as \$\$
            begin
                perform pg_advisory_xact_lock({$lock});
                if (select count(*) from lunar_staff s
                        where s.id <> losing_id and staff_is_active(s) and staff_holds_super_admin(s.id)) < {$minimum} then
                    raise exception 'At least two active super admins must remain.' using errcode = 'P0001';
                end if;
            end;
            \$\$;

            create or replace function guard_super_admin_floor_on_staff() returns trigger language plpgsql as \$\$
            begin
                if tg_op = 'DELETE'
                        or old.activated_at is distinct from new.activated_at
                        or old.deactivated_at is distinct from new.deactivated_at
                        or old.deleted_at is distinct from new.deleted_at
                        or old.app_authentication_secret is distinct from new.app_authentication_secret then
                    perform pg_advisory_xact_lock({$lock});
                    if staff_is_active(old) and staff_holds_super_admin(old.id)
                            and (tg_op = 'DELETE' or not staff_is_active(new)) then
                        perform assert_super_admin_floor(old.id);
                    end if;
                end if;
                return coalesce(new, old);
            end;
            \$\$;

            create trigger lunar_staff_super_admin_floor before update or delete on lunar_staff
                for each row execute function guard_super_admin_floor_on_staff();

            create or replace function guard_super_admin_floor_on_role_change() returns trigger language plpgsql as \$\$
            declare
                super_admin_id bigint := (select r.id from roles r where r.name = 'super_admin' and r.guard_name = 'staff');
            begin
                if (tg_op <> 'DELETE' and new.role_id = super_admin_id) or (tg_op <> 'INSERT' and old.role_id = super_admin_id) then
                    perform pg_advisory_xact_lock({$lock});
                end if;
                if tg_op <> 'INSERT' and old.role_id = super_admin_id and old.model_type = 'staff'
                        and (tg_op = 'DELETE' or new.role_id <> old.role_id or new.model_id <> old.model_id or new.model_type <> old.model_type)
                        and exists (select 1 from lunar_staff s where s.id = old.model_id and staff_is_active(s)) then
                    perform assert_super_admin_floor(old.model_id);
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end;
            \$\$;

            create trigger model_has_roles_super_admin_floor before insert or update or delete on model_has_roles
                for each row execute function guard_super_admin_floor_on_role_change();

            create or replace function protect_super_admin_role() returns trigger language plpgsql as \$\$
            begin
                if old.name = 'super_admin' and old.guard_name = 'staff'
                        and (tg_op = 'DELETE' or new.name <> old.name or new.guard_name <> old.guard_name) then
                    raise exception 'The super admin role can''t be renamed or deleted.' using errcode = 'P0001';
                end if;
                if tg_op = 'UPDATE' and new.name = 'super_admin' and old.name <> 'super_admin' then
                    raise exception 'The name super_admin is reserved.' using errcode = 'P0001';
                end if;
                return coalesce(new, old);
            end;
            \$\$;

            create trigger roles_protect_super_admin before update or delete on roles
                for each row execute function protect_super_admin_role();

            create or replace function refuse_reserved_permission_names() returns trigger language plpgsql as \$\$
            begin
                if new.name in ({$reserved}) then
                    raise exception 'The permission name % is reserved.', new.name using errcode = 'P0001';
                end if;
                return new;
            end;
            \$\$;

            create trigger permissions_reserved_names before insert or update on permissions
                for each row execute function refuse_reserved_permission_names();

            create or replace function refuse_unguarded_restore_grant_writes() returns trigger language plpgsql as \$\$
            begin
                if coalesce(current_setting('app.restore_grants_write', true), '') <> 'on' then
                    raise exception 'Restore grants change only through App\\Auth\\RestoreGrants, which needs a super admin and a fresh code.';
                end if;
                if tg_level = 'STATEMENT' then
                    return null;
                end if;
                return coalesce(new, old);
            end;
            \$\$;

            create trigger staff_restore_grants_guarded before insert or update or delete on staff_restore_grants
                for each row execute function refuse_unguarded_restore_grant_writes();
            create trigger staff_restore_grants_no_truncate before truncate on staff_restore_grants
                for each statement execute function refuse_unguarded_restore_grant_writes();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists staff_restore_grants_no_truncate on staff_restore_grants;
            drop trigger if exists staff_restore_grants_guarded on staff_restore_grants;
            drop function if exists refuse_unguarded_restore_grant_writes();
            drop trigger if exists permissions_reserved_names on permissions;
            drop function if exists refuse_reserved_permission_names();
            drop trigger if exists roles_protect_super_admin on roles;
            drop function if exists protect_super_admin_role();
            drop trigger if exists model_has_roles_super_admin_floor on model_has_roles;
            drop function if exists guard_super_admin_floor_on_role_change();
            drop trigger if exists lunar_staff_super_admin_floor on lunar_staff;
            drop function if exists guard_super_admin_floor_on_staff();
            drop function if exists assert_super_admin_floor(bigint);
            drop function if exists staff_holds_super_admin(bigint);
            drop function if exists staff_is_active(lunar_staff);
            SQL);

        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->dropColumn('session_version');
        });
    }
};
