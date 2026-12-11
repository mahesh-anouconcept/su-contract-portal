<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 11C: a person who has left. The row stays, so orders, the ledger and reports keep their
 * history. `left_on` is a date in Australia/Sydney; it is set only on a deactivated person, and
 * `left_by_type` (client or staff) is set exactly when `left_on` is. `personal_data_removed_at` is
 * set when the name and email were de-identified (and only for someone who left).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_user', function (Blueprint $table) {
            $table->date('left_on')->nullable();
            $table->string('left_by_type', 6)->nullable();
            $table->timestamp('personal_data_removed_at')->nullable();
        });

        DB::statement('alter table contract_user add constraint contract_user_left_needs_deactivation check (left_on is null or deactivated_at is not null)');
        DB::statement("alter table contract_user add constraint contract_user_left_by_matches check ((left_on is null) = (left_by_type is null) and (left_by_type is null or left_by_type in ('client', 'staff')))");
        DB::statement('alter table contract_user add constraint contract_user_removed_needs_left check (personal_data_removed_at is null or left_on is not null)');
        DB::statement('create index contract_user_left_on on contract_user (contract_id, left_on) where left_on is not null');
    }

    public function down(): void
    {
        DB::statement('drop index contract_user_left_on');
        DB::statement('alter table contract_user drop constraint contract_user_removed_needs_left');
        DB::statement('alter table contract_user drop constraint contract_user_left_by_matches');
        DB::statement('alter table contract_user drop constraint contract_user_left_needs_deactivation');

        Schema::table('contract_user', function (Blueprint $table) {
            $table->dropColumn(['left_on', 'left_by_type', 'personal_data_removed_at']);
        });
    }
};
