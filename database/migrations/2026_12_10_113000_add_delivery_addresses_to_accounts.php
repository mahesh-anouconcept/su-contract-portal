<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12C: branches, sites and sub-agents get a delivery address (the same fields as 12D's
 * people's addresses). A sub-agent account is flagged, so orders for people under it can go to
 * the sub-agent's own address when the contract says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('is_sub_agent')->default(false);
            $table->string('address_recipient', 100)->nullable();
            $table->string('address_line_one', 100)->nullable();
            $table->string('address_line_two', 100)->nullable();
            $table->string('address_suburb', 60)->nullable();
            $table->string('address_state', 3)->nullable();
            $table->char('address_postcode', 4)->nullable();
            $table->string('address_phone', 20)->nullable();
            $table->string('address_instructions', 200)->nullable();
        });

        // An address is either complete (recipient, line one, suburb, state, postcode) or absent.
        DB::statement("alter table accounts add constraint accounts_address_complete check ((address_line_one is null and address_suburb is null and address_state is null and address_postcode is null and address_recipient is null) or (address_line_one is not null and address_suburb is not null and address_state in ('ACT','NSW','NT','QLD','SA','TAS','VIC','WA') and address_postcode ~ '^[0-9]{4}$' and address_recipient is not null))");
    }

    public function down(): void
    {
        DB::statement('alter table accounts drop constraint accounts_address_complete');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn([
                'is_sub_agent', 'address_recipient', 'address_line_one', 'address_line_two', 'address_suburb',
                'address_state', 'address_postcode', 'address_phone', 'address_instructions',
            ]);
        });
    }
};
