<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12B: the order's state, buyer, wearer and totals; approval steps; refund requests; and the
 * add-only log of state changes.
 *
 * Every link to another contract-owned row is a composite (contract_id, id) foreign key. Order
 * lines arrive with task 13A, so order_line_id has no foreign key yet. Money is integer cents.
 */
return new class extends Migration
{
    private const STATES = "'draft', 'awaiting_payment', 'awaiting_approval', 'approved', 'sent_to_shipstation', 'partially_shipped', 'shipped', 'delivered', 'rejected', 'approval_expired', 'payment_expired', 'cancelled'";

    public function up(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            $table->string('state', 20)->default('draft');
            $table->unsignedBigInteger('buyer_membership_id')->nullable();
            $table->unsignedBigInteger('wearer_membership_id')->nullable();
            $table->unsignedBigInteger('employer_total_cents')->default(0);
            $table->unsignedBigInteger('card_total_cents')->default(0);
            $table->unsignedBigInteger('gst_total_cents')->default(0);
            $table->string('approval_mode', 24)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('card_paid_at')->nullable();

            $table->unique(['contract_id', 'order_id']);
            $table->foreign(['contract_id', 'buyer_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'wearer_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->index(['contract_id', 'state']);
        });

        Schema::create('order_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedSmallInteger('round')->default(1);
            $table->unsignedSmallInteger('step');
            $table->string('kind', 12);
            $table->string('decision', 10)->default('pending');
            $table->unsignedBigInteger('decided_by_membership_id')->nullable();
            $table->foreignId('decided_by_staff_id')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['order_id', 'round', 'step']);
            $table->foreign(['contract_id', 'order_id'])->references(['contract_id', 'order_id'])->on('order_details')->restrictOnDelete();
            $table->foreign(['contract_id', 'decided_by_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->index(['contract_id', 'decision', 'expires_at']);
        });

        Schema::create('refund_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_line_id'); // foreign key added by task 13A
            $table->string('cause', 60);
            $table->unsignedBigInteger('amount_cents');
            $table->string('status', 10)->default('pending'); // task 14 moves it on
            // Task 14. The intent is filled in when the refund is sent, from the order, if 12B did not know it.
            $table->string('payment_intent_id')->nullable();
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('failure_reason', 500)->nullable();
            // A failed refund repaid another way (a bank transfer). Only then does it count against the cap again.
            $table->string('alternative_refund_reference', 120)->nullable();
            $table->timestamp('alternative_refund_recorded_at')->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);

            // A retry of the same cause is refused; a different cause is a new refund.
            $table->unique(['order_line_id', 'cause']);
            $table->foreign(['contract_id', 'order_id'])->references(['contract_id', 'order_id'])->on('order_details')->restrictOnDelete();
            $table->index(['contract_id', 'status']);
        });

        Schema::create('order_state_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('from_state', 20);
            $table->string('to_state', 20);
            $table->string('actor_type', 10);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_label', 60)->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');

            $table->foreign(['contract_id', 'order_id'])->references(['contract_id', 'order_id'])->on('order_details')->restrictOnDelete();
            $table->index(['order_id', 'id']);
        });

        $states = self::STATES;
        DB::unprepared(<<<SQL
            alter table order_details add constraint order_details_state_check check (state in ({$states}));
            alter table order_details add constraint order_details_approval_mode_check
                check (approval_mode is null or approval_mode in ('none', 'su', 'client_admin', 'both', 'over_allocation_only'));

            alter table order_approvals add constraint order_approvals_kind_check check (kind in ('su', 'client_admin'));
            alter table order_approvals add constraint order_approvals_step_check check (step in (1, 2));
            alter table order_approvals add constraint order_approvals_decision_check check (decision in ('pending', 'approved', 'rejected', 'closed'));
            alter table order_approvals add constraint order_approvals_reason_check
                check (decision <> 'rejected' or (reason is not null and length(trim(reason)) >= 3));
            -- Only the right kind of person decides a step: staff for an SU step, a client person for a client step.
            alter table order_approvals add constraint order_approvals_decider_check check (
                (decision = 'pending' and decided_at is null and decided_by_staff_id is null and decided_by_membership_id is null)
                -- closed: the order ended while the step was open; nobody decided it
                or (decision = 'closed' and decided_at is not null and decided_by_staff_id is null and decided_by_membership_id is null)
                or (decision in ('approved', 'rejected') and decided_at is not null and (
                    (kind = 'su' and decided_by_staff_id is not null and decided_by_membership_id is null)
                    or (kind = 'client_admin' and decided_by_membership_id is not null and decided_by_staff_id is null)))
            );

            alter table refund_requests add constraint refund_requests_amount_check check (amount_cents > 0);
            alter table refund_requests add constraint refund_requests_status_check check (status in ('pending', 'sent', 'done', 'failed'));
            alter table refund_requests add constraint refund_requests_sent_has_refund check (status not in ('sent', 'done') or stripe_refund_id is not null);
            alter table refund_requests add constraint refund_requests_alternative_when_failed check (alternative_refund_recorded_at is null or status = 'failed');

            alter table order_state_changes add constraint order_state_changes_states_check
                check (from_state in ({$states}) and to_state in ({$states}) and from_state <> to_state);
            alter table order_state_changes add constraint order_state_changes_actor_check check (
                (actor_type in ('staff', 'client') and actor_id is not null)
                or (actor_type = 'system' and actor_id is null and actor_label is not null)
            );

            -- The database holds the same transition map as App\Enums\OrderState (a test keeps them in step).
            create or replace function order_details_check_state() returns trigger language plpgsql as $$
            begin
                if new.state <> old.state and not ((old.state || '>' || new.state) = any (array['draft>awaiting_payment', 'draft>awaiting_approval', 'draft>approved', 'awaiting_payment>awaiting_approval', 'awaiting_payment>approved', 'awaiting_payment>payment_expired', 'awaiting_payment>cancelled', 'awaiting_approval>approved', 'awaiting_approval>rejected', 'awaiting_approval>approval_expired', 'awaiting_approval>cancelled', 'approved>sent_to_shipstation', 'approved>awaiting_approval', 'approved>cancelled', 'sent_to_shipstation>partially_shipped', 'sent_to_shipstation>shipped', 'sent_to_shipstation>approved', 'partially_shipped>shipped', 'partially_shipped>cancelled', 'shipped>delivered'])) then
                    raise exception 'an order can''t move from % to %', old.state, new.state;
                end if;
                return new;
            end
            $$;
            create trigger order_details_state_moves before update of state on order_details
                for each row execute function order_details_check_state();

            create or replace function order_state_changes_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'order state changes are add-only';
            end
            $$;
            create trigger order_state_changes_no_update_delete before update or delete on order_state_changes
                for each row execute function order_state_changes_append_only();
            create trigger order_state_changes_no_truncate before truncate on order_state_changes
                for each statement execute function order_state_changes_append_only();
            SQL);

        $role = config('audit.app_role');

        if (is_string($role) && $role !== '') {
            $quoted = DB::getQueryGrammar()->wrap($role);
            DB::unprepared("revoke update, delete, truncate on order_state_changes from {$quoted};");
        }
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists order_details_state_moves on order_details; drop function if exists order_details_check_state();');
        Schema::dropIfExists('order_state_changes');
        DB::unprepared('drop function if exists order_state_changes_append_only();');
        Schema::dropIfExists('refund_requests');
        Schema::dropIfExists('order_approvals');
        Schema::table('order_details', function (Blueprint $table) {
            $table->dropForeign(['contract_id', 'buyer_membership_id']);
            $table->dropForeign(['contract_id', 'wearer_membership_id']);
            $table->dropIndex(['contract_id', 'state']);
            $table->dropUnique(['contract_id', 'order_id']);
            $table->dropColumn(['state', 'buyer_membership_id', 'wearer_membership_id', 'employer_total_cents', 'card_total_cents', 'gst_total_cents', 'approval_mode', 'submitted_at', 'card_paid_at']);
        });
    }
};
