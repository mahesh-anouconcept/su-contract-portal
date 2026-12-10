<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 13A wires task 14's payments to orders: the intent id lives on the order, a payment is
 * written once per intent, refund requests are tied to their order, and the database itself keeps
 * a line's refunds at or below what the card paid for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            $table->string('payment_intent_id')->nullable()->unique();
        });

        Schema::table('lunar_transactions', function (Blueprint $table) {
            // One capture per payment intent per order: a repeated webhook cannot record it twice.
            $table->unique(['contract_id', 'order_id', 'reference', 'type'], 'lunar_transactions_one_per_reference');
        });

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->foreign(['contract_id', 'order_id'], 'refund_requests_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            create or replace function refund_requests_check_cap() returns trigger language plpgsql as $$
            declare
                line_total bigint;
                already bigint;
            begin
                -- The line row is the lock, so two refunds for one line are checked one after the other.
                select total into line_total from lunar_order_lines where id = new.order_line_id for update;

                if new.status <> 'failed' or new.alternative_refund_recorded_at is not null then
                    select coalesce(sum(amount_cents), 0) into already from refund_requests
                        where order_line_id = new.order_line_id and id is distinct from new.id
                        and (status <> 'failed' or alternative_refund_recorded_at is not null);

                    if already + new.amount_cents > line_total then
                        raise exception 'refunds for an order line can''t be more than the line was paid';
                    end if;
                end if;

                return new;
            end
            $$;
            create trigger refund_requests_cap before insert or update of amount_cents, status, alternative_refund_recorded_at on refund_requests
                for each row execute function refund_requests_check_cap();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists refund_requests_cap on refund_requests; drop function if exists refund_requests_check_cap();');
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropForeign('refund_requests_contract_order_fk'));
        Schema::table('lunar_transactions', fn (Blueprint $table) => $table->dropUnique('lunar_transactions_one_per_reference'));
        Schema::table('order_details', fn (Blueprint $table) => $table->dropColumn('payment_intent_id'));
    }
};
