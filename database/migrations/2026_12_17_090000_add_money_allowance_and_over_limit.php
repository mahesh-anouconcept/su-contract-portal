<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A limit counted in money, and an order line that went over the limit with approval.
 *
 * Money uses the same allowance machinery as items (accounts, periods, rules, the add-only ledger), with the unit of a group
 * set to money: its rules give `amount_cents`, and each ledger entry of a money account is in cents. A line still reserves one entry
 * per unit, each for the unit's price, so release and return work unit by unit exactly as they do for items. The ledger's checks
 * relax from "exactly one" to "one or more" per entry, and the reversal trigger now also requires a release or return to give back
 * exactly what the reserve took (which for an items entry is the same one unit as before).
 *
 * One money group per contract. A money group has no products: the limit applies to every product the person's payer terms cover.
 *
 * An order line planned as "over the limit, approved by the named approver" is marked `over_limit`; the approval stamps
 * `over_limit_approved_at`. The employer pays it, with no allowance group (the contract's approval mode routes it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allowance_groups', function (Blueprint $table) {
            $table->string('unit', 5)->default('items');
        });

        Schema::table('allowance_rules', function (Blueprint $table) {
            $table->unsignedInteger('amount_cents')->nullable();
        });

        Schema::table('lunar_order_lines', function (Blueprint $table) {
            $table->boolean('over_limit')->default(false);
            $table->timestamp('over_limit_approved_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            alter table allowance_groups add constraint allowance_groups_unit_check check (unit in ('items', 'money'));
            create unique index allowance_groups_one_money on allowance_groups (contract_id) where unit = 'money';

            alter table allowance_rules add constraint allowance_rules_amount_check
                check (amount_cents is null or (amount_cents <= 100000000 and quantity = 0));

            alter table lunar_order_lines add constraint lunar_order_lines_over_limit_check
                check ((not over_limit or (payer = 'employer' and allowance_group_id is null)) and (over_limit_approved_at is null or over_limit));

            alter table allowance_entries drop constraint allowance_entries_type_sign_check;
            alter table allowance_entries add constraint allowance_entries_type_sign_check check (
                (type = 'grant' and quantity > 0 and source in ('start', 'reset'))
                or (type = 'expire' and quantity < 0 and source in ('reset', 'adjust_end', 'release_after_reset'))
                or (type = 'adjust' and quantity <> 0 and source is null and reason is not null and requested_by is not null)
                or (type in ('reserve', 'cover') and quantity <= -1 and source is null)
                or (type in ('release', 'return') and quantity >= 1 and source is null)
            );

            create or replace function allowance_entries_check_reversal() returns trigger language plpgsql as $$
            declare
                reversed allowance_entries%rowtype;
            begin
                if new.reverses_entry_id is null then
                    return new;
                end if;

                select * into reversed from allowance_entries where id = new.reverses_entry_id;

                if reversed.id is null or reversed.allowance_account_id <> new.allowance_account_id then
                    raise exception 'an allowance reversal must point at an entry of the same account';
                end if;

                if (new.type = 'release' and not (reversed.type = 'reserve' and reversed.order_line_id = new.order_line_id))
                    or (new.type = 'return' and not (reversed.type in ('reserve', 'cover') and reversed.order_line_id = new.order_line_id))
                    or (new.source = 'adjust_end' and not (reversed.type = 'adjust' and reversed.quantity > 0))
                    or (new.source = 'release_after_reset' and reversed.type not in ('release', 'return')) then
                    raise exception 'this allowance entry can''t reverse a % entry', reversed.type;
                end if;

                if new.type in ('release', 'return') and new.quantity <> -reversed.quantity then
                    raise exception 'an allowance release or return must give back exactly what the reserve took';
                end if;

                return new;
            end
            $$;

            -- A line may reserve from two accounts at once (its items limit and the money limit), so the units are counted per account.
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
                    select count(*) into used from allowance_entries where order_line_id = new.order_line_id and allowance_account_id = new.allowance_account_id and type in ('reserve', 'cover');
                    if used > units then
                        raise exception 'a line can''t have more reserved and covered units than its quantity';
                    end if;
                elsif new.type in ('release', 'return') then
                    select count(*) into used from allowance_entries where order_line_id = new.order_line_id and allowance_account_id = new.allowance_account_id and type in ('release', 'return');
                    if used > units then
                        raise exception 'a line can''t have more released and returned units than its quantity';
                    end if;
                end if;

                return new;
            end
            $$;
            SQL);
    }

    public function down(): void
    {
        // Rollback is not supported once money rows exist.
        DB::unprepared(<<<'SQL'
            alter table allowance_entries drop constraint allowance_entries_type_sign_check;
            alter table allowance_entries add constraint allowance_entries_type_sign_check check (
                (type = 'grant' and quantity > 0 and source in ('start', 'reset'))
                or (type = 'expire' and quantity < 0 and source in ('reset', 'adjust_end', 'release_after_reset'))
                or (type = 'adjust' and quantity <> 0 and source is null and reason is not null and requested_by is not null)
                or (type in ('reserve', 'cover') and quantity = -1 and source is null)
                or (type in ('release', 'return') and quantity = 1 and source is null)
            );
            alter table lunar_order_lines drop constraint lunar_order_lines_over_limit_check;
            alter table allowance_rules drop constraint allowance_rules_amount_check;
            drop index allowance_groups_one_money;
            alter table allowance_groups drop constraint allowance_groups_unit_check;
            SQL);

        Schema::table('lunar_order_lines', fn (Blueprint $table) => $table->dropColumn(['over_limit', 'over_limit_approved_at']));
        Schema::table('allowance_rules', fn (Blueprint $table) => $table->dropColumn('amount_cents'));
        Schema::table('allowance_groups', fn (Blueprint $table) => $table->dropColumn('unit'));
    }
};
