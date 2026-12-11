<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task B1: a failure on an early page of a capped poll must not be forgotten when the poll resumes.
 * This flag keeps "a shipment failed in this poll" until the poll finishes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipstation_sync_state', function (Blueprint $table) {
            $table->boolean('resume_held')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('shipstation_sync_state', function (Blueprint $table) {
            $table->dropColumn('resume_held');
        });
    }
};
