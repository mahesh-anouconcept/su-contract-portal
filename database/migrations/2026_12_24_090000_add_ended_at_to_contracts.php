<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Task G2: when and why a contract became Ended. "staff" means End now, "date" means the live version's end date passed.
 * Both are set when the status becomes Ended and cleared when it leaves Ended. They decide which version may bring an
 * Ended contract back (ContractLifecycle::target). Contracts that ended before this column existed have neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_reason', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['ended_at', 'ended_reason']);
        });
    }
};
