<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 14: the Stripe event ledger. The refund_requests table belongs to 12B's migration
 * (create_payer_approvals), which carries task 14's columns and checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per Stripe event ever received. The unique id is what makes a repeat delivery
        // change nothing. Written and settled inside the processing transaction, so a row only
        // exists if its processing committed. No payload is stored (it can hold customer data).
        Schema::create('stripe_events', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_event_id')->unique();
            $table->string('type');
            $table->string('outcome')->default('received');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_events');
    }
};
