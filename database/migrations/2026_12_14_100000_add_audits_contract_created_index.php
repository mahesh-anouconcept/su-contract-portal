<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 11B: the activity log lists a contract's audit rows newest first, so it needs this index.
 * Adding an index does not change a row, so the append-only rules on the table are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audits', function (Blueprint $table): void {
            $table->index(['contract_id', 'created_at'], 'audits_contract_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('audits', function (Blueprint $table): void {
            $table->dropIndex('audits_contract_created_index');
        });
    }
};
