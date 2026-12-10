<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 13A: Lunar's order tables join the contract scope (rulebook rule 2), before any order exists.
 *
 * Orders, order lines, order addresses and transactions each get `contract_id` (NOT NULL) and a
 * composite same-contract foreign key to their parent, so the database itself refuses a line or
 * address in a different contract from its order. An order line also records who it is for, the
 * product, who pays, the allowance group, and the shipped, returned and employer-covered counts
 * that tasks 12A, 12B and 16 read. Every charge is a typed line (product, decoration, freight or
 * adjustment) with its payer, cents excluding GST (sub_total), GST cents (tax_total) and the
 * contract version. Money is integer cents; a unit price is GST included, so the total is always
 * unit price times quantity.
 *
 * It then adds the foreign keys 12A and 12B left for this task: allowance entries and adjustment
 * requests to order lines (composite, same contract), refund requests to the line and its order,
 * and order_details to its order (same contract). Triggers keep the unit counts of an allowance
 * line inside the line's quantity. Stripe's payment intents table arrives with task 14, which
 * must carry `contract_id` and the same composite key.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['lunar_orders', 'lunar_order_lines', 'lunar_order_addresses', 'lunar_transactions'] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException("Existing rows in {$table} need a reviewed contract assignment before migration.");
            }
        }

        Schema::table('lunar_orders', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unique(['contract_id', 'id'], 'lunar_orders_contract_id_key');
        });

        Schema::table('lunar_order_lines', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id'); // the wearer
            $table->string('line_type', 10)->default('product'); // product, decoration, freight or adjustment
            $table->unsignedBigInteger('product_id')->nullable(); // set on product and decoration lines
            $table->unsignedBigInteger('contract_version_id'); // the version the order was placed under
            $table->string('payer', 8);
            $table->unsignedBigInteger('allowance_group_id')->nullable();
            $table->unsignedSmallInteger('shipped')->default(0);
            $table->unsignedSmallInteger('returned')->default(0);
            $table->unsignedSmallInteger('employer_units')->default(0); // card units later covered by the allowance
            $table->date('delivered_on')->nullable();

            $table->unique(['contract_id', 'id'], 'lunar_order_lines_contract_id_key');
            $table->unique(['contract_id', 'order_id', 'id'], 'lunar_order_lines_contract_order_id_key');
            $table->foreign(['contract_id', 'order_id'], 'lunar_order_lines_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->foreign(['contract_id', 'membership_id'], 'lunar_order_lines_contract_member_fk')
                ->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'contract_version_id'], 'lunar_order_lines_contract_version_fk')
                ->references(['contract_id', 'id'])->on('contract_versions')->restrictOnDelete();
            $table->foreign(['contract_id', 'product_id'], 'lunar_order_lines_contract_product_fk')
                ->references(['contract_id', 'product_id'])->on('contract_products')->restrictOnDelete();
            $table->foreign(['contract_id', 'allowance_group_id'], 'lunar_order_lines_contract_group_fk')
                ->references(['contract_id', 'id'])->on('allowance_groups')->restrictOnDelete();
            $table->index('membership_id');
        });

        Schema::table('lunar_order_addresses', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id'], 'lunar_order_addresses_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->unique(['order_id', 'type'], 'lunar_order_addresses_one_per_type');
        });

        Schema::table('lunar_transactions', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id'], 'lunar_transactions_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
        });

        Schema::table('order_details', function (Blueprint $table) {
            $table->string('checkout_key', 36)->nullable();
            $table->foreign(['contract_id', 'order_id'], 'order_details_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            // A double click on "Place order" sends the same key twice: one order.
            $table->unique(['contract_id', 'checkout_key'], 'order_details_one_per_checkout');
        });

        Schema::table('allowance_entries', function (Blueprint $table) {
            $table->foreign(['contract_id', 'order_line_id'], 'allowance_entries_contract_line_fk')
                ->references(['contract_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
        });

        Schema::table('allowance_adjustment_requests', function (Blueprint $table) {
            $table->foreign(['contract_id', 'order_line_id'], 'allowance_requests_contract_line_fk')
                ->references(['contract_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
            $table->index('order_line_id');
        });

        Schema::table('refund_requests', function (Blueprint $table) {
            // The refund's line must be in the refund's own order and contract.
            $table->foreign(['contract_id', 'order_id', 'order_line_id'], 'refund_requests_contract_order_line_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            alter table lunar_orders add constraint lunar_orders_totals_check
                check (total = sub_total + tax_total + shipping_total - discount_total);
            alter table lunar_order_lines add constraint lunar_order_lines_payer_check check (payer in ('employer', 'employee'));
            -- Every charge is its own typed line. Product lines name a product; the other types come from task 8's blocks.
            alter table lunar_order_lines add constraint lunar_order_lines_type_check
                check (line_type in ('product', 'decoration', 'freight', 'adjustment') and (line_type <> 'product' or product_id is not null));
            alter table lunar_order_lines add constraint lunar_order_lines_quantity_check check (quantity >= 1 and quantity <= 999);
            -- A line's total is its unit price (GST included) times its quantity, with the GST inside it.
            alter table lunar_order_lines add constraint lunar_order_lines_total_check
                check (total = unit_price * quantity and tax_total <= total and sub_total + tax_total = total and discount_total = 0);
            alter table lunar_order_lines add constraint lunar_order_lines_counts_check
                check (shipped <= quantity and returned <= quantity and employer_units <= quantity);
            -- Allowance units come only from employer-paid lines.
            alter table lunar_order_lines add constraint lunar_order_lines_group_check
                check (allowance_group_id is null or payer = 'employer');
            alter table lunar_order_addresses add constraint lunar_order_addresses_type_check check (type in ('shipping', 'billing'));

            -- The units of an allowance line stay inside its quantity (every entry is posted under the order lock).
            -- It runs after the insert, so the unique indexes report a duplicate first; the counts include the new row.
            create or replace function allowance_entries_check_line_units() returns trigger language plpgsql as $$
            declare
                units integer;
                used integer;
            begin
                if new.order_line_id is null then
                    return new;
                end if;

                select quantity into units from lunar_order_lines where id = new.order_line_id;

                if new.type = 'cover' and new.unit_no > units then
                    raise exception 'a covered unit number can''t be above the line''s quantity';
                end if;

                if new.type in ('reserve', 'cover') then
                    select count(*) into used from allowance_entries where order_line_id = new.order_line_id and type in ('reserve', 'cover');
                    if used > units then
                        raise exception 'a line can''t have more reserved and covered units than its quantity';
                    end if;
                elsif new.type in ('release', 'return') then
                    select count(*) into used from allowance_entries where order_line_id = new.order_line_id and type in ('release', 'return');
                    if used > units then
                        raise exception 'a line can''t have more released and returned units than its quantity';
                    end if;
                end if;

                return new;
            end
            $$;
            create trigger allowance_entries_line_units after insert on allowance_entries
                for each row execute function allowance_entries_check_line_units();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists allowance_entries_line_units on allowance_entries;
            drop function if exists allowance_entries_check_line_units();
            alter table lunar_order_addresses drop constraint lunar_order_addresses_type_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_group_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_counts_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_total_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_quantity_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_type_check;
            alter table lunar_order_lines drop constraint lunar_order_lines_payer_check;
            alter table lunar_orders drop constraint lunar_orders_totals_check;
            SQL);

        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropForeign('refund_requests_contract_order_line_fk'));
        Schema::table('allowance_adjustment_requests', function (Blueprint $table) {
            $table->dropForeign('allowance_requests_contract_line_fk');
            $table->dropIndex(['order_line_id']);
        });
        Schema::table('allowance_entries', fn (Blueprint $table) => $table->dropForeign('allowance_entries_contract_line_fk'));
        Schema::table('order_details', function (Blueprint $table) {
            $table->dropUnique('order_details_one_per_checkout');
            $table->dropForeign('order_details_contract_order_fk');
            $table->dropColumn('checkout_key');
        });
        Schema::table('lunar_transactions', function (Blueprint $table) {
            $table->dropForeign('lunar_transactions_contract_order_fk');
            $table->dropConstrainedForeignId('contract_id');
        });
        Schema::table('lunar_order_addresses', function (Blueprint $table) {
            $table->dropUnique('lunar_order_addresses_one_per_type');
            $table->dropForeign('lunar_order_addresses_contract_order_fk');
            $table->dropConstrainedForeignId('contract_id');
        });
        Schema::table('lunar_order_lines', function (Blueprint $table) {
            $table->dropForeign('lunar_order_lines_contract_group_fk');
            $table->dropForeign('lunar_order_lines_contract_product_fk');
            $table->dropForeign('lunar_order_lines_contract_version_fk');
            $table->dropForeign('lunar_order_lines_contract_member_fk');
            $table->dropForeign('lunar_order_lines_contract_order_fk');
            $table->dropUnique('lunar_order_lines_contract_order_id_key');
            $table->dropUnique('lunar_order_lines_contract_id_key');
            $table->dropIndex(['membership_id']);
            $table->dropColumn(['membership_id', 'line_type', 'contract_version_id', 'product_id', 'payer', 'allowance_group_id', 'shipped', 'returned', 'employer_units', 'delivered_on']);
            $table->dropConstrainedForeignId('contract_id');
        });
        Schema::table('lunar_orders', function (Blueprint $table) {
            $table->dropUnique('lunar_orders_contract_id_key');
            $table->dropConstrainedForeignId('contract_id');
        });
    }
};
