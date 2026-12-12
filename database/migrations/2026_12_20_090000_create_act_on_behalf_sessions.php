<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Redesign R7: act on behalf.
 *
 * - act_on_behalf_sessions: one row per session a staff member opens to act for a client person.
 *   A composite same-contract key makes the database refuse a person from another contract. A
 *   partial unique index allows one open session per staff member.
 * - audits.acting_staff_id: the staff member acting when the row was written (the row's actor is
 *   the person). Nullable; old rows stay as they are and the hash chain only includes the value
 *   when it is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('act_on_behalf_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('lunar_staff')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->string('reason', 500);
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 30)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->index(['contract_id', 'started_at']);
            $table->foreign(['contract_id', 'membership_id'], 'act_on_behalf_contract_person_fk')
                ->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            create unique index act_on_behalf_one_open_per_staff on act_on_behalf_sessions (staff_id) where ended_at is null;
            alter table act_on_behalf_sessions add constraint act_on_behalf_reason_check check (char_length(reason) between 10 and 500);
            alter table act_on_behalf_sessions add constraint act_on_behalf_end_check check ((ended_at is null) = (end_reason is null));
        SQL);

        Schema::table('audits', function (Blueprint $table) {
            $table->unsignedBigInteger('acting_staff_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('audits', fn (Blueprint $table) => $table->dropColumn('acting_staff_id'));
        Schema::dropIfExists('act_on_behalf_sessions');
    }
};
