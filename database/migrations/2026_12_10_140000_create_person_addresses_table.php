<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12D: people's own delivery addresses. Each belongs to one membership of the same contract
 * (composite key), and a person has at most one default address (partial unique index).
 * The membership remembers when its "add your address" reminder was last emailed, so a reminder
 * goes at most once a week.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->string('label', 30);
            $table->string('recipient', 100);
            $table->string('line_one', 100);
            $table->string('line_two', 100)->nullable();
            $table->string('suburb', 60);
            $table->string('state', 3);
            $table->char('postcode', 4);
            $table->char('country', 2)->default('AU');
            $table->string('phone', 20)->nullable();
            $table->string('instructions', 200)->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('gnaf_pid', 20)->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->foreign(['contract_id', 'membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->index('membership_id');
        });

        DB::statement("alter table person_addresses add constraint person_addresses_valid check (state in ('ACT','NSW','NT','QLD','SA','TAS','VIC','WA') and postcode ~ '^[0-9]{4}$' and country = 'AU')");
        DB::statement('create unique index person_addresses_one_default on person_addresses (membership_id) where is_default');

        Schema::table('contract_user', function (Blueprint $table) {
            $table->timestamp('address_reminder_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_user', fn (Blueprint $table) => $table->dropColumn('address_reminder_sent_at'));
        Schema::dropIfExists('person_addresses');
    }
};
