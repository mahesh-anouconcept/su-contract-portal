<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BP1a: each saved state of a library block, numbered. Versions can only be added: triggers
 * refuse UPDATE, DELETE and TRUNCATE for every role, and the app's database role (audit.app_role)
 * gets no UPDATE, DELETE or TRUNCATE on the table either (as for contract_versions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_block_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_block_id')->constrained('library_blocks')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->jsonb('fields');
            $table->foreignId('created_by')->constrained('lunar_staff')->restrictOnDelete();
            $table->timestampTz('created_at');

            $table->unique(['library_block_id', 'number']);
        });

        DB::statement('alter table library_block_versions add constraint library_block_versions_number check (number >= 1)');

        DB::unprepared(<<<'SQL'
            create or replace function library_block_versions_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'library block versions are append-only';
            end
            $$;
            create trigger library_block_versions_no_update_delete before update or delete on library_block_versions
                for each row execute function library_block_versions_append_only();
            create trigger library_block_versions_no_truncate before truncate on library_block_versions
                for each statement execute function library_block_versions_append_only();
            SQL);

        $role = config('audit.app_role');

        if (is_string($role) && $role !== '') {
            $quoted = DB::getQueryGrammar()->wrap($role);
            DB::unprepared("revoke update, delete, truncate on library_block_versions from {$quoted};");
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists library_block_versions_no_truncate on library_block_versions;
            drop trigger if exists library_block_versions_no_update_delete on library_block_versions;
            drop function if exists library_block_versions_append_only();
            SQL);

        Schema::dropIfExists('library_block_versions');
    }
};
