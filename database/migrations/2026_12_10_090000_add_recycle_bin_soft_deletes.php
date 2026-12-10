<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 19: soft deletes for the client-owned records that exist so far, and contract archiving.
 *
 * A soft-deleted row keeps its place in every composite key, so nothing is ever removed. Reusable
 * values (role names, one membership per person, the one main admin, the one open invitation) are
 * unique only among live rows, so a deleted record never blocks a new one. A restore that would
 * clash is refused by the restore itself, with a clear message.
 */
return new class extends Migration
{
    private const TABLES = ['accounts', 'client_roles', 'contract_user', 'user_invitations', 'contract_products', 'contract_product_variants'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        // Contracts are archived, never deleted. The status before archiving comes back on restore.
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('archived_from', 20)->nullable();
            $table->timestamp('archived_at')->nullable();
        });

        DB::statement('drop index client_roles_name_per_contract');
        DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name)) where deleted_at is null');

        Schema::table('contract_user', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
        });
        DB::statement('create unique index contract_user_one_per_person on contract_user (user_id) where deleted_at is null');

        DB::statement('drop index contract_user_one_main_admin');
        DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null and deleted_at is null');

        DB::statement('drop index user_invitations_one_active');
        DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null and deleted_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index user_invitations_one_active');
        DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null');

        DB::statement('drop index contract_user_one_main_admin');
        DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null');

        DB::statement('drop index contract_user_one_per_person');
        Schema::table('contract_user', function (Blueprint $table) {
            $table->unique('user_id');
        });

        DB::statement('drop index client_roles_name_per_contract');
        DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['archived_from', 'archived_at']);
        });

        foreach (array_reverse(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
