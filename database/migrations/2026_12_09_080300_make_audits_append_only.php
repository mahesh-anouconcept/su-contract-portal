<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit rows can only be added. Two layers:
 * 1. Triggers refuse UPDATE, DELETE and TRUNCATE for every role, the owner included.
 * 2. The app's own database role (audit.app_role) gets no UPDATE, DELETE or TRUNCATE on audits,
 *    and, not being the owner, cannot disable the triggers.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function audits_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'audits are append-only';
            end
            $$;
            create trigger audits_no_update_delete before update or delete on audits
                for each row execute function audits_append_only();
            create trigger audits_no_truncate before truncate on audits
                for each statement execute function audits_append_only();
            SQL);

        $role = config('audit.app_role');

        if (! is_string($role) || $role === '') {
            return;
        }

        if (DB::scalar('select count(*) from pg_roles where rolname = ?', [$role]) === 0) {
            throw new RuntimeException("Database role [{$role}] (audit.app_role) does not exist.");
        }

        $quoted = DB::getQueryGrammar()->wrap($role);

        DB::unprepared(<<<SQL
            grant usage on schema public to {$quoted};
            grant select, insert, update, delete on all tables in schema public to {$quoted};
            grant usage, select on all sequences in schema public to {$quoted};
            alter default privileges in schema public grant select, insert, update, delete on tables to {$quoted};
            alter default privileges in schema public grant usage, select on sequences to {$quoted};
            revoke update, delete, truncate on audits from {$quoted};
            revoke delete, truncate on audit_chain_head from {$quoted};
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists audits_no_truncate on audits;
            drop trigger if exists audits_no_update_delete on audits;
            drop function if exists audits_append_only();
            SQL);
    }
};
