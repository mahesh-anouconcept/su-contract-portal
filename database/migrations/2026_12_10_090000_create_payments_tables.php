<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 14: the Stripe event ledger and refund requests.
 *
 * order_id and order_line_id have no foreign key yet: orders arrive in 13A, which adds composite
 * (contract_id, id) foreign keys to them. See docs/plans/task-14-build-notes.md.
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

        Schema::create('refund_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_line_id');
            // What triggered it (a side exit, a cancellation, a return, cover, a manual refund).
            // A second partial cancellation of the same line is a new cause.
            $table->string('cause', 60);
            $table->unsignedInteger('amount_cents');
            $table->string('status', 10)->default('pending');
            $table->string('payment_intent_id');
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('failure_reason', 500)->nullable();
            // A failed refund repaid another way (a bank transfer). Only then does it stop counting against the cap.
            $table->string('alternative_refund_reference', 120)->nullable();
            $table->timestamp('alternative_refund_recorded_at')->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->unique(['order_line_id', 'cause']);
            $table->index(['order_id']);
            $table->index(['status']);
        });
        DB::statement('alter table refund_requests add constraint refund_requests_amount_positive check (amount_cents > 0)');
        DB::statement("alter table refund_requests add constraint refund_requests_status_valid check (status in ('pending', 'sent', 'done', 'failed'))");
        DB::statement("alter table refund_requests add constraint refund_requests_sent_has_refund check (status not in ('sent', 'done') or stripe_refund_id is not null)");
        DB::statement("alter table refund_requests add constraint refund_requests_alternative_when_failed check (alternative_refund_recorded_at is null or status = 'failed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_requests');
        Schema::dropIfExists('stripe_events');
    }
};
