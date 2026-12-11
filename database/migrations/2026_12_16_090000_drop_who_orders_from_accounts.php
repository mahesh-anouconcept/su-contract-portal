<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task B4a decision 1: who may order has one source, the contract's `who_can_order` block. The
 * per-account column was never read by the engine. Roles already narrow ordering per person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('who_orders');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('who_orders', 20)->default('people');
        });
    }
};
