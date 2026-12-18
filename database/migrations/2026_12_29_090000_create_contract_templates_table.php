<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Templates (plan piece 5): a saved copy of a contract's setup, kept by staff and shared across contracts. It holds no client data
 * (no people, orders, invoices, addresses or contacts); it does keep the contract's product prices, because templates are staff tools.
 * Global (no contract), soft deleted so a deleted template can come back, audited by the model. A name is unique among kept templates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->foreignId('source_contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->string('source_contract_name', 120);
            $table->foreignId('created_by')->constrained('lunar_staff')->restrictOnDelete();
            $table->jsonb('setup');
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('create unique index contract_templates_name_unique on contract_templates (lower(name)) where deleted_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_templates');
    }
};
