<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 16A: ShipStation dispatch and shipments.
 *
 * - shipstation_dispatches: one row per order sent to ShipStation (the order key SU-{order}-{batch}).
 * - shipments: one row per ShipStation shipment. The ShipStation shipment id is unique, so a
 *   shipment seen twice changes nothing.
 * - shipment_lines: the units of one order line in one shipment. One row per shipment and line.
 * - shipstation_sync_state: where the polling stopped, and when it last ran. Not contract-owned.
 *
 * Every contract-owned row names its order and lines with composite keys, so a shipment can never
 * hold another contract's order or line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipstation_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedSmallInteger('batch')->default(1);
            $table->string('order_key', 60)->unique();
            $table->unsignedBigInteger('shipstation_order_id')->nullable();
            $table->string('store_id', 40)->nullable();
            $table->string('status', 10)->default('pending'); // pending, sent or failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'shipstation_dispatches_contract_id_key');
            $table->unique(['order_id', 'batch'], 'shipstation_dispatches_one_per_batch');
            $table->foreign(['contract_id', 'order_id'], 'shipstation_dispatches_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->index(['status', 'id']);
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('shipstation_shipment_id')->unique();
            $table->string('carrier_code', 60)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->date('ship_date')->nullable();
            $table->string('status', 10)->default('applied'); // applied, or skipped (kept for staff, changes nothing)
            $table->string('problem', 300)->nullable();
            $table->timestamp('voided_at')->nullable(); // voided in ShipStation after we processed it
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'shipments_contract_id_key');
            $table->unique(['contract_id', 'order_id', 'id'], 'shipments_contract_order_id_key');
            $table->foreign(['contract_id', 'order_id'], 'shipments_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->index(['order_id', 'ship_date']);
        });

        Schema::create('shipment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('order_line_id');
            $table->unsignedSmallInteger('quantity');
            $table->timestamps();

            $table->unique(['shipment_id', 'order_line_id'], 'shipment_lines_one_per_shipment_and_line');
            $table->foreign(['contract_id', 'order_id', 'shipment_id'], 'shipment_lines_contract_shipment_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('shipments')->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id', 'order_line_id'], 'shipment_lines_contract_line_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
            $table->index('order_line_id');
        });

        Schema::create('shipstation_sync_state', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->timestamp('cursor_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipstation_sync_state');
        Schema::dropIfExists('shipment_lines');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('shipstation_dispatches');
    }
};
