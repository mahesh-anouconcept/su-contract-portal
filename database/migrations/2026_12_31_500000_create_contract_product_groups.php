<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A contract's own product groups (for example Tops, Bottoms, Footwear). A group belongs to one contract and never to the global product,
 * so the same product can sit in different groups on two contracts. A contract product holds its group in `contract_product_group_id`;
 * the composite foreign key makes a group of another contract impossible. Written only by App\Lunar\Staff\ContractProductGroups.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_product_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['contract_id', 'name']);
            $table->unique(['id', 'contract_id'], 'contract_product_groups_id_contract_key');
        });

        Schema::table('contract_products', function (Blueprint $table) {
            $table->unsignedBigInteger('contract_product_group_id')->nullable();
            $table->foreign(['contract_product_group_id', 'contract_id'], 'contract_products_group_fk')
                ->references(['id', 'contract_id'])->on('contract_product_groups')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contract_products', function (Blueprint $table) {
            $table->dropForeign('contract_products_group_fk');
            $table->dropColumn('contract_product_group_id');
        });
        Schema::dropIfExists('contract_product_groups');
    }
};
