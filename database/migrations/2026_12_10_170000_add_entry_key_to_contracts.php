<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 7B: a random, rotatable key per contract for its branded sign-in address (/c/{key}/login).
 * Null until staff create it. It is a lookup key only; the signature on the link is what is trusted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('entry_key', 24)->nullable()->unique();
        });

        DB::statement("alter table contracts add constraint contracts_entry_key_format check (entry_key is null or entry_key ~ '^[A-Za-z0-9]{24}$')");
    }

    public function down(): void
    {
        DB::statement('alter table contracts drop constraint contracts_entry_key_format');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('entry_key');
        });
    }
};
