<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task CF: the values of the fields people add to the Staff details field group. They are asked for each person, so they live on
 * the person's place in the contract: field key => value. The membership is contract-owned and audited, so these values are too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_user', function (Blueprint $table) {
            $table->jsonb('field_values')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('contract_user', function (Blueprint $table) {
            $table->dropColumn('field_values');
        });
    }
};
