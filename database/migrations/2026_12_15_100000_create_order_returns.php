<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 16B-1: returns.
 *
 * - order_returns: one return request for one order. Its RMA number is RMA-{order}-{n}. The form
 *   token is made by the server when the form opens and is unique, so a double click requests once.
 *   A trigger allows only the moves requested > approved or rejected, approved > received,
 *   received > completed. The row is never deleted.
 * - order_return_lines: the units of one order line in one return, one row per return and line.
 *   Staff record the received count and condition at receipt, and the units accepted for money.
 * - A product line can never have more returned units than shipped units.
 *
 * Every row carries contract_id and composite same-contract keys, so the database itself refuses
 * a return of another contract's order or line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedSmallInteger('number');
            $table->string('rma', 30)->unique();
            $table->string('kind', 15);
            $table->string('status', 10)->default('requested');
            $table->string('reason', 200);
            $table->string('note', 500)->nullable();
            $table->string('form_token', 32)->unique();
            $table->string('requested_by_type', 10);
            $table->unsignedBigInteger('requested_by_id');
            $table->boolean('outside_window')->default(false);
            $table->unsignedBigInteger('decided_by_staff_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->unsignedBigInteger('received_by_staff_id')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('completed_by_staff_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'order_returns_contract_id_key');
            $table->unique(['contract_id', 'order_id', 'id'], 'order_returns_contract_order_id_key');
            $table->unique(['order_id', 'number'], 'order_returns_one_number_per_order');
            $table->foreign(['contract_id', 'order_id'], 'order_returns_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->index(['status', 'id']);
        });

        Schema::create('order_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_return_id');
            $table->unsignedBigInteger('order_line_id');
            $table->unsignedSmallInteger('quantity');
            $table->unsignedSmallInteger('received_quantity')->nullable();
            $table->string('condition', 15)->nullable();
            $table->unsignedSmallInteger('accepted_quantity')->nullable();
            $table->unsignedInteger('refunded_cents')->default(0);
            $table->timestamps();

            $table->unique(['order_return_id', 'order_line_id'], 'order_return_lines_one_per_return_and_line');
            $table->foreign(['contract_id', 'order_id', 'order_return_id'], 'order_return_lines_contract_return_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('order_returns')->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id', 'order_line_id'], 'order_return_lines_contract_line_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
            $table->index('order_line_id');
        });

        DB::unprepared(<<<'SQL'
            alter table order_returns add constraint order_returns_kind_check check (kind in ('change_of_mind', 'faulty'));
            alter table order_returns add constraint order_returns_status_check check (status in ('requested', 'approved', 'rejected', 'received', 'completed'));
            alter table order_returns add constraint order_returns_requester_check check (requested_by_type in ('client', 'staff'));
            alter table order_return_lines add constraint order_return_lines_counts_check
                check (quantity >= 1 and (received_quantity is null or received_quantity <= quantity)
                    and (accepted_quantity is null or accepted_quantity <= coalesce(received_quantity, 0)));
            alter table order_return_lines add constraint order_return_lines_condition_check
                check (condition is null or condition in ('as_new', 'faulty', 'wearer_damaged'));

            create or replace function order_returns_check_status() returns trigger language plpgsql as $$
            begin
                if new.status <> old.status and not ((old.status || '>' || new.status) = any (array[
                    'requested>approved', 'requested>rejected', 'approved>received', 'received>completed'
                ])) then
                    raise exception 'a return can''t move from % to %', old.status, new.status;
                end if;
                return new;
            end
            $$;
            create trigger order_returns_status_moves before update of status on order_returns
                for each row execute function order_returns_check_status();

            -- A product line can never have more returned units than shipped units.
            alter table lunar_order_lines drop constraint lunar_order_lines_counts_check;
            alter table lunar_order_lines add constraint lunar_order_lines_counts_check
                check (shipped + cancelled <= quantity and returned <= quantity and employer_units <= quantity
                    and (line_type <> 'product' or returned <= shipped));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            alter table lunar_order_lines drop constraint lunar_order_lines_counts_check;
            alter table lunar_order_lines add constraint lunar_order_lines_counts_check
                check (shipped + cancelled <= quantity and returned <= quantity and employer_units <= quantity);
            drop trigger if exists order_returns_status_moves on order_returns;
            drop function if exists order_returns_check_status();
            SQL);

        Schema::dropIfExists('order_return_lines');
        Schema::dropIfExists('order_returns');
    }
};
