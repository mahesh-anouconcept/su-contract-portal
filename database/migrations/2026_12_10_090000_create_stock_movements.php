<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('lunar_product_variants')->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('lunar_staff')->restrictOnDelete();
            $table->integer('previous_quantity');
            $table->integer('new_quantity');
            $table->string('reason', 200);
            $table->timestamps();
            $table->index('product_variant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
