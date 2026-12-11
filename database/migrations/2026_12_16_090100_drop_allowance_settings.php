<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task B4a decision 2: allowance periods and the cover window have one source, the `allowance` block of
 * the contract version. The per-contract settings table and its staff form are gone. Nothing live
 * used the table yet (launch is after this), so no data is carried over; down() restores the empty shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('allowance_settings');
    }

    public function down(): void
    {
        Schema::create('allowance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->unique()->constrained()->restrictOnDelete();
            $table->string('reset_basis', 20)->default('anniversary');
            $table->date('anchor_date')->nullable();
            $table->unsignedSmallInteger('period_months')->default(12);
            $table->unsignedSmallInteger('cover_window_days')->default(60);
            $table->timestamps();
        });
    }
};
