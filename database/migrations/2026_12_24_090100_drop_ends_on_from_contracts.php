<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Task G2 (builder spec 7b, item 11): the end date is a rule of the live version, so the column is retired.
 * Nothing reads it any more. Its audit history stays in the audit table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('ends_on');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->date('ends_on')->nullable();
        });
    }
};
