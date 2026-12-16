<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BP2a: where each card sits on a contract's Blueprint canvas. One row per contract, `cards` is
 * `{block_key: {x, y}}`. A layout is not contract behaviour, so it is never part of a version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_canvas_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->unique()->constrained()->restrictOnDelete();
            $table->jsonb('cards')->default('{}');
            $table->timestamps();
        });

        DB::statement("alter table contract_canvas_layouts add constraint contract_canvas_layouts_cards check (jsonb_typeof(cards) = 'object')");
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_canvas_layouts');
    }
};
