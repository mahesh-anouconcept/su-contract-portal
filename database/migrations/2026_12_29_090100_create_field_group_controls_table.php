<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field group controls (plan piece 10): for one field group of one contract, who made it and when, whether it is locked (only the
 * person who locked it changes it), disabled, or made optional although the contract normally needs it. One row per contract and group.
 * Written only by App\ContractEngine\Components\FieldGroupControls. It is not part of a contract version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_group_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('group_key', 40);
            $table->string('component', 40)->nullable();
            $table->boolean('locked')->default(false);
            $table->foreignId('locked_by')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->boolean('disabled')->default(false);
            $table->boolean('optional')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['contract_id', 'group_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_group_controls');
    }
};
