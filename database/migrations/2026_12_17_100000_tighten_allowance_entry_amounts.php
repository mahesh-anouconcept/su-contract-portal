<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The database enforces what the application already does: one unit is one entry.
 *
 * The earlier money migration relaxed the ledger's sign check to "one or more" per entry, which let an items account take a -5 reserve.
 * This trigger checks every line entry (reserve, cover, release, return) against its account's unit: an items account takes exactly 1,
 * and a money account takes exactly the line's unit price in cents. The cover index also becomes per account, because a covered
 * unit of a money-limited contract posts one entry to the items account and one to the money account.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            drop index allowance_entries_one_cover_per_unit;
            create unique index allowance_entries_one_cover_per_unit on allowance_entries (order_line_id, allowance_account_id, unit_no) where type = 'cover';

            create or replace function allowance_entries_check_unit_amount() returns trigger language plpgsql as $$
            declare
                account_unit text;
                price integer;
            begin
                if new.type not in ('reserve', 'cover', 'release', 'return') then
                    return new;
                end if;

                select g.unit into account_unit
                    from allowance_accounts a join allowance_groups g on g.id = a.allowance_group_id
                    where a.id = new.allowance_account_id;

                if account_unit = 'items' and abs(new.quantity) <> 1 then
                    raise exception 'an items allowance entry is exactly one unit';
                end if;

                if account_unit = 'money' then
                    select unit_price into price from lunar_order_lines where id = new.order_line_id;

                    if price is null or abs(new.quantity) <> price then
                        raise exception 'a money allowance entry is exactly the line''s unit price';
                    end if;
                end if;

                return new;
            end
            $$;
            create trigger allowance_entries_unit_amount before insert on allowance_entries
                for each row execute function allowance_entries_check_unit_amount();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger allowance_entries_unit_amount on allowance_entries;
            drop function allowance_entries_check_unit_amount();
            drop index allowance_entries_one_cover_per_unit;
            create unique index allowance_entries_one_cover_per_unit on allowance_entries (order_line_id, unit_no) where type = 'cover';
            SQL);
    }
};
