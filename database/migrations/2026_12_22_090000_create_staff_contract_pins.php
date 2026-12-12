<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redesign R2b: the contracts a staff member pins to the sidebar (Figma "Pinned contracts"). One row for each
 * staff member and contract. A pin never grants access: the sidebar lists a pin only while the staff member may
 * still see the contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_contract_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('lunar_staff')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['staff_id', 'contract_id']);
            $table->index('contract_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_contract_pins');
    }
};
