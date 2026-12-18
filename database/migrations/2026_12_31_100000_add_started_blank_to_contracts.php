<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A contract started blank (plan 1a, requirement NEW-17) is built by hand in Structure, field group by field group, with nothing
 * added for it. The flag tells the builder not to add the field groups every other contract gets on opening. Written only when the
 * contract is made (NewContract).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('started_blank')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('started_blank');
        });
    }
};
