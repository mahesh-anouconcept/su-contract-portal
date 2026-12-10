<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 11A: which contracts a staff member may see. A staff member is limited by default (deny by
 * default); the super admin role and a person the super admin sets to "all contracts" are not. A
 * limited person sees only the contracts in `staff_contract_access`, and none when they have no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->boolean('contracts_limited')->default(true);
        });

        Schema::create('staff_contract_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('lunar_staff')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('lunar_staff')->nullOnDelete();
            $table->timestamps();
            $table->unique(['staff_id', 'contract_id']);
            $table->index('contract_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_contract_access');
        Schema::table('lunar_staff', fn (Blueprint $table) => $table->dropColumn('contracts_limited'));
    }
};
