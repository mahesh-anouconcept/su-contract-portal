<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task F1: a person's saved address goes to the recycle bin instead of being removed.
 *
 * The one-default-per-person key counts live rows only, so deleting a default and promoting another
 * address never clashes with the deleted row. A restore that would give a person a second default
 * is handled by PersonAddress itself (a restored address never becomes a second default).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('person_addresses', function (Blueprint $table) {
            $table->softDeletes();
        });

        DB::statement('drop index person_addresses_one_default');
        DB::statement('create unique index person_addresses_one_default on person_addresses (membership_id) where is_default and deleted_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index person_addresses_one_default');
        DB::statement('create unique index person_addresses_one_default on person_addresses (membership_id) where is_default');

        Schema::table('person_addresses', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
