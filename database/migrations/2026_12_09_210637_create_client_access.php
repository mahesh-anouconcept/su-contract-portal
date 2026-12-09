<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 4B: client memberships, client roles and client invitations.
 *
 * Every table is contract-owned, and every link to another contract-owned row is a composite
 * (contract_id, id) foreign key, so the database itself refuses a cross-contract link.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The contract's published access ceiling: the client permissions it allows. Null allows none.
        // Task 8's "What clients can do" block writes it on publish.
        Schema::table('contracts', function (Blueprint $table) {
            $table->json('client_ceiling')->nullable();
        });

        // Client people are pending until they accept their invitation, like staff. The session version
        // ends their other sessions when they are deactivated or their MFA changes (as 4A does for staff).
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('activated_at')->nullable();
            $table->unsignedInteger('session_version')->default(0);
        });

        Schema::create('client_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('level');
            $table->json('permissions')->default('[]');
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
        });
        DB::statement('create unique index client_roles_name_per_contract on client_roles (contract_id, lower(name))');
        // Levels 1-99; the main admin sits above every role at 100 and holds no role row.
        DB::statement('alter table client_roles add constraint client_roles_level_range check (level between 1 and 99)');

        Schema::create('contract_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            // One contract per person (YAGNI): a person who works for two clients gets two sign-ins.
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('client_role_id')->nullable();
            $table->boolean('is_main_admin')->default(false);
            $table->boolean('can_restore')->default(false);
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->foreign(['contract_id', 'account_id'])->references(['contract_id', 'id'])->on('accounts')->restrictOnDelete();
            $table->foreign(['contract_id', 'client_role_id'])->references(['contract_id', 'id'])->on('client_roles')->restrictOnDelete();
            $table->index('account_id');
            $table->index('client_role_id');
        });
        DB::statement('alter table contract_user add constraint contract_user_role_or_main_admin check (is_main_admin or client_role_id is not null)');
        DB::statement('alter table contract_user add constraint contract_user_restore_main_admin_only check (not can_restore or is_main_admin)');
        DB::statement('create unique index contract_user_one_main_admin on contract_user (contract_id) where is_main_admin and deactivated_at is null');

        Schema::create('user_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by_membership_id')->nullable();
            $table->foreignId('created_by_staff_id')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamps();

            $table->foreign(['contract_id', 'membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'created_by_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->index('membership_id');
        });
        DB::statement('create unique index user_invitations_one_active on user_invitations (membership_id) where used_at is null and revoked_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_invitations');
        Schema::dropIfExists('contract_user');
        Schema::dropIfExists('client_roles');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['activated_at', 'session_version']));
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn('client_ceiling'));
    }
};
