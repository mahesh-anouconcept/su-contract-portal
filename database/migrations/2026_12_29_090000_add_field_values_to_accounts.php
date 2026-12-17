<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Details "Per branch or site": the values of the fields people added to a field group, kept for one branch or site (field key =>
 * value). The account is contract-owned and audited, so these values are too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->jsonb('field_values')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('field_values');
        });
    }
};
