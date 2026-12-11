<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task B4a decision 2: allowance periods and the cover window have one source, the `allowance` block of
 * the contract version. The per-contract settings table and its staff form are gone. Nothing live
 * used the table yet (launch is after this), so no data is carried over; down() restores the empty table with its original checks.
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

        DB::unprepared(<<<'SQL'
            alter table allowance_settings add constraint allowance_settings_basis_check
                check (reset_basis in ('anniversary', 'fixed_date') and (reset_basis <> 'fixed_date' or anchor_date is not null));
            alter table allowance_settings add constraint allowance_settings_period_check check (period_months in (6, 12, 18, 24, 36));
            alter table allowance_settings add constraint allowance_settings_window_check check (cover_window_days between 0 and 365);
        SQL);
    }
};
