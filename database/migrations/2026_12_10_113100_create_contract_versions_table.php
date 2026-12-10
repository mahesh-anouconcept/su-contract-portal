<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12C: a published contract is frozen as a numbered version. Versions can only be added:
 * triggers refuse UPDATE, DELETE and TRUNCATE for every role, and the app's database role
 * (audit.app_role) gets no UPDATE, DELETE or TRUNCATE on the table either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->timestampTz('effective_from');
            $table->string('allowance_mode', 20);
            $table->foreignId('published_by')->constrained('lunar_staff')->restrictOnDelete();
            $table->timestampTz('published_at');
            $table->jsonb('snapshot');
            $table->timestamps();

            $table->unique(['contract_id', 'number']);
            $table->unique(['contract_id', 'id']);
            $table->index(['contract_id', 'effective_from']);
        });

        DB::statement("alter table contract_versions add constraint contract_versions_allowance_mode check (allowance_mode in ('next_reset', 'apply_now') and number >= 1)");

        DB::unprepared(<<<'SQL'
            create or replace function contract_versions_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'contract versions are append-only';
            end
            $$;
            create trigger contract_versions_no_update_delete before update or delete on contract_versions
                for each row execute function contract_versions_append_only();
            create trigger contract_versions_no_truncate before truncate on contract_versions
                for each statement execute function contract_versions_append_only();
            SQL);

        $role = config('audit.app_role');

        if (is_string($role) && $role !== '') {
            $quoted = DB::getQueryGrammar()->wrap($role);
            DB::unprepared("revoke update, delete, truncate on contract_versions from {$quoted};");
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists contract_versions_no_truncate on contract_versions;
            drop trigger if exists contract_versions_no_update_delete on contract_versions;
            drop function if exists contract_versions_append_only();
            SQL);

        Schema::dropIfExists('contract_versions');
    }
};
