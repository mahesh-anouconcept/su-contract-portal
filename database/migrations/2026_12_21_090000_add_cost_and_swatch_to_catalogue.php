<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4a: what an item costs us (integer cents, staff only, never shown to a client) and the colour
 * swatch of an option value (#RRGGBB). Both are written only through audited writers.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('lunar.database.table_prefix', 'lunar_');

        Schema::table($prefix.'products', function (Blueprint $table) {
            $table->unsignedInteger('cost_cents')->nullable();
        });

        Schema::table($prefix.'product_option_values', function (Blueprint $table) {
            $table->string('swatch_hex', 7)->nullable();
        });
    }

    public function down(): void
    {
        $prefix = config('lunar.database.table_prefix', 'lunar_');

        Schema::table($prefix.'products', fn (Blueprint $table) => $table->dropColumn('cost_cents'));
        Schema::table($prefix.'product_option_values', fn (Blueprint $table) => $table->dropColumn('swatch_hex'));
    }
};
