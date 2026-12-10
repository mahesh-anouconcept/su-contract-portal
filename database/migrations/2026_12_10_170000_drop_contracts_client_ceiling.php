<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The client permission ceiling lives in each published contract version (its snapshot) and takes
 * effect when the version starts. The live copy on the contract row is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn('client_ceiling'));
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $table) => $table->json('client_ceiling')->nullable());
    }
};
