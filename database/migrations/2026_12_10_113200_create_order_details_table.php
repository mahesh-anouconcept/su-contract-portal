<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12C: our record beside each Lunar order. It pins the contract version the order was
 * placed under (same contract, composite key) and keeps the checkout field values. The pinned
 * version and the order it belongs to can never change, and the record is never deleted.
 * 13A adds contract_id to lunar_orders and the composite key from here to the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('lunar_orders')->restrictOnDelete();
            $table->unsignedBigInteger('contract_version_id');
            $table->jsonb('checkout_fields')->default('[]');
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->foreign(['contract_id', 'contract_version_id'])->references(['contract_id', 'id'])->on('contract_versions')->restrictOnDelete();
            $table->index('contract_version_id');
        });

        DB::unprepared(<<<'SQL'
            create or replace function order_details_pinned() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'order details are never deleted';
                end if;
                if new.contract_version_id <> old.contract_version_id or new.order_id <> old.order_id or new.contract_id <> old.contract_id then
                    raise exception 'an order keeps the contract version it was placed under';
                end if;
                return new;
            end
            $$;
            create trigger order_details_keep_version before update or delete on order_details
                for each row execute function order_details_pinned();
            create or replace function order_details_no_truncate() returns trigger language plpgsql as $$
            begin
                raise exception 'order details are never deleted';
            end
            $$;
            create trigger order_details_no_truncate before truncate on order_details
                for each statement execute function order_details_no_truncate();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists order_details_no_truncate on order_details;
            drop function if exists order_details_no_truncate();
            drop trigger if exists order_details_keep_version on order_details;
            drop function if exists order_details_pinned();
            SQL);

        Schema::dropIfExists('order_details');
    }
};
