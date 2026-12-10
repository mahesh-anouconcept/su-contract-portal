<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Task 14: the event ledger takes one change in the database: received becomes its outcome. No delete. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function stripe_events_guard() returns trigger language plpgsql as $$
            begin
                if tg_op in ('DELETE', 'TRUNCATE') then
                    raise exception 'stripe_events rows are never deleted or truncated';
                end if;
                if old.outcome <> 'received' or new.outcome = 'received'
                    or new.id <> old.id or new.stripe_event_id <> old.stripe_event_id
                    or new.type <> old.type or new.created_at is distinct from old.created_at then
                    raise exception 'stripe_events rows only take their outcome, once';
                end if;
                return new;
            end
            $$;
            create trigger stripe_events_guard_rows before update or delete on stripe_events
                for each row execute function stripe_events_guard();
            create trigger stripe_events_no_truncate before truncate on stripe_events
                for each statement execute function stripe_events_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists stripe_events_no_truncate on stripe_events;
            drop trigger if exists stripe_events_guard_rows on stripe_events;
            drop function if exists stripe_events_guard();
            SQL);
    }
};
