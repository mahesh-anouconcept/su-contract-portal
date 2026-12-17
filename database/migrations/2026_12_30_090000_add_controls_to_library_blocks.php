<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field group controls for the shared library (follow-up to plan piece 10): a library field group can be locked (only the person who
 * locked it changes it), disabled (not offered to any contract, kept by those that have it) or made optional (a ready-made group
 * the contracts normally need). Written only by App\ContractEngine\Components\FieldGroupControls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->boolean('locked')->default(false);
            $table->foreignId('locked_by')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->boolean('disabled')->default(false);
            $table->boolean('optional')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('locked_by');
            $table->dropColumn(['locked', 'disabled', 'optional']);
        });
    }
};
