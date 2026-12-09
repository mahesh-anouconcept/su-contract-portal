<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Task 4A: staff roles.
 * - Roles get a one-line description for the roles screen.
 * - Staff can be deactivated (and reactivated) without being deleted.
 * - Restore grants: the only way besides super_admin to pass the `restore.any` gate.
 * - The three Spatie pivot tables refuse writes unless App\Auth\StaffRoles has switched on its
 *   transaction-local flag, so no role or permission assignment can skip its audit row. This is a
 *   guard against code paths that bypass the action, not against SQL injection (the app role could
 *   set the flag itself); the app-level listener gives the same refusal with a clear message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('description', 255)->nullable();
        });

        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable();
        });

        Schema::create('staff_restore_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('lunar_staff')->restrictOnDelete();
            $table->foreignId('granted_by')->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamps();
            $table->index('granted_by');
            $table->index('revoked_by');
        });

        DB::statement('create unique index staff_restore_grants_one_active on staff_restore_grants (staff_id) where revoked_at is null');

        DB::unprepared(<<<'SQL'
            create or replace function refuse_unaudited_role_writes() returns trigger language plpgsql as $$
            begin
                if coalesce(current_setting('app.staff_roles_write', true), '') <> 'on' then
                    raise exception 'Role and permission assignments change only through App\Auth\StaffRoles, which audits them.';
                end if;
                if tg_level = 'STATEMENT' then
                    return null;
                end if;
                return coalesce(new, old);
            end;
            $$;

            create trigger model_has_roles_audited before insert or update or delete on model_has_roles
                for each row execute function refuse_unaudited_role_writes();
            create trigger model_has_roles_no_truncate before truncate on model_has_roles
                for each statement execute function refuse_unaudited_role_writes();
            create trigger model_has_permissions_audited before insert or update or delete on model_has_permissions
                for each row execute function refuse_unaudited_role_writes();
            create trigger model_has_permissions_no_truncate before truncate on model_has_permissions
                for each statement execute function refuse_unaudited_role_writes();
            create trigger role_has_permissions_audited before insert or update or delete on role_has_permissions
                for each row execute function refuse_unaudited_role_writes();
            create trigger role_has_permissions_no_truncate before truncate on role_has_permissions
                for each statement execute function refuse_unaudited_role_writes();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists model_has_roles_audited on model_has_roles;
            drop trigger if exists model_has_roles_no_truncate on model_has_roles;
            drop trigger if exists model_has_permissions_audited on model_has_permissions;
            drop trigger if exists model_has_permissions_no_truncate on model_has_permissions;
            drop trigger if exists role_has_permissions_audited on role_has_permissions;
            drop trigger if exists role_has_permissions_no_truncate on role_has_permissions;
            drop function if exists refuse_unaudited_role_writes();
            SQL);

        Schema::dropIfExists('staff_restore_grants');

        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->dropColumn('deactivated_at');
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
