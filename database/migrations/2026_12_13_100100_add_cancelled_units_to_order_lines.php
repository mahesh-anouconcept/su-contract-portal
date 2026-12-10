<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 16A, "cancel the rest": an order line counts the units cancelled after part of the order
 * shipped. Shipped and cancelled units together never go above the units ordered. A partly shipped
 * order can now only move to shipped (never cancelled), so the database's move map loses that move.
 */
return new class extends Migration
{
    private const OLD_MOVES = "'draft>awaiting_payment', 'draft>awaiting_approval', 'draft>approved', 'awaiting_payment>awaiting_approval', 'awaiting_payment>approved', 'awaiting_payment>payment_expired', 'awaiting_payment>cancelled', 'awaiting_approval>approved', 'awaiting_approval>rejected', 'awaiting_approval>approval_expired', 'awaiting_approval>cancelled', 'approved>sent_to_shipstation', 'approved>awaiting_approval', 'approved>cancelled', 'sent_to_shipstation>partially_shipped', 'sent_to_shipstation>shipped', 'sent_to_shipstation>approved', 'partially_shipped>shipped', 'partially_shipped>cancelled', 'shipped>delivered'";

    private const NEW_MOVES = "'draft>awaiting_payment', 'draft>awaiting_approval', 'draft>approved', 'awaiting_payment>awaiting_approval', 'awaiting_payment>approved', 'awaiting_payment>payment_expired', 'awaiting_payment>cancelled', 'awaiting_approval>approved', 'awaiting_approval>rejected', 'awaiting_approval>approval_expired', 'awaiting_approval>cancelled', 'approved>sent_to_shipstation', 'approved>awaiting_approval', 'approved>cancelled', 'sent_to_shipstation>partially_shipped', 'sent_to_shipstation>shipped', 'sent_to_shipstation>approved', 'partially_shipped>shipped', 'shipped>delivered'";

    public function up(): void
    {
        Schema::table('lunar_order_lines', function (Blueprint $table) {
            $table->unsignedSmallInteger('cancelled')->default(0);
        });

        DB::unprepared(<<<'SQL'
            alter table lunar_order_lines drop constraint lunar_order_lines_counts_check;
            alter table lunar_order_lines add constraint lunar_order_lines_counts_check
                check (shipped + cancelled <= quantity and returned <= quantity and employer_units <= quantity);
            SQL);

        $this->replaceMoves(self::NEW_MOVES);
    }

    public function down(): void
    {
        $this->replaceMoves(self::OLD_MOVES);

        DB::unprepared(<<<'SQL'
            alter table lunar_order_lines drop constraint lunar_order_lines_counts_check;
            alter table lunar_order_lines add constraint lunar_order_lines_counts_check
                check (shipped <= quantity and returned <= quantity and employer_units <= quantity);
            SQL);

        Schema::table('lunar_order_lines', function (Blueprint $table) {
            $table->dropColumn('cancelled');
        });
    }

    /** Static lists from this file's own constants: no user input. */
    private function replaceMoves(string $moves): void
    {
        DB::unprepared(<<<SQL
            create or replace function order_details_check_state() returns trigger language plpgsql as \$\$
            begin
                if new.state <> old.state and not ((old.state || '>' || new.state) = any (array[{$moves}])) then
                    raise exception 'an order can''t move from % to %', old.state, new.state;
                end if;
                return new;
            end
            \$\$;
            SQL);
    }
};
