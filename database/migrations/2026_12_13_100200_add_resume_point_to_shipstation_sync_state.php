<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 16A: when a poll stops at the page cap, it must go on from the page it reached, not move the
 * bookmark past shipments it never read. These columns hold that resume point until the poll finishes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipstation_sync_state', function (Blueprint $table) {
            $table->string('resume_list', 10)->nullable(); // created or voided
            $table->unsignedSmallInteger('resume_page')->nullable();
            $table->timestamp('resume_started_at')->nullable(); // when the first, capped run began: the bookmark moves here when the poll finishes
        });
    }

    public function down(): void
    {
        Schema::table('shipstation_sync_state', function (Blueprint $table) {
            $table->dropColumn(['resume_list', 'resume_page', 'resume_started_at']);
        });
    }
};
