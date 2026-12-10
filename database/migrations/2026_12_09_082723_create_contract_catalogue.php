<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lunar_product_variants', function (Blueprint $table) {
            $table->unique(['product_id', 'id'], 'lunar_variants_product_id_key');
        });

        Schema::create('contract_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained('lunar_products')->restrictOnDelete();
            $table->unique(['contract_id', 'product_id']);
            $table->timestamps();
        });

        Schema::create('contract_product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id');
            $table->foreignId('product_variant_id');
            $table->foreign(['contract_id', 'product_id'], 'contract_variant_product_fk')
                ->references(['contract_id', 'product_id'])->on('contract_products')->restrictOnDelete();
            $table->foreign(['product_id', 'product_variant_id'], 'contract_variant_lunar_variant_fk')
                ->references(['product_id', 'id'])->on('lunar_product_variants')->restrictOnDelete();
            $table->unique(['contract_id', 'product_variant_id']);
            $table->index(['contract_id', 'product_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_product_variants');
        Schema::dropIfExists('contract_products');

        Schema::table('lunar_product_variants', function (Blueprint $table) {
            $table->dropUnique('lunar_variants_product_id_key');
        });
    }
};
