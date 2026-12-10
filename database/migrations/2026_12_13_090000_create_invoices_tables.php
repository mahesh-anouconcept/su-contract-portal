<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 15: employer invoices.
 *
 * - business_details: our own legal details, one row, printed on every tax invoice.
 * - invoice_counters: one row per number series (invoice, credit_note). A number is taken only at
 *   Send (or when a credit note is issued), by locking the row, so the series has no gaps.
 * - invoices: invoices and credit notes (kind). Money is integer cents, GST included, with the GST
 *   in gst_cents. Once sent or issued the row is locked: a trigger lets only a void (sent to void),
 *   the email time and the void details change. Invoices are never deleted.
 * - invoice_lines: the units billed per order line. Lines can change only while the invoice is a draft.
 * - invoice_payments: add-only. A correction is a reversal row.
 * - invoice_write_offs: units a person chose never to bill again (add-only).
 *
 * Every table carries contract_id and composite same-contract keys, so the database itself refuses
 * a line, payment or credit in another contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_details', function (Blueprint $table) {
            $table->id();
            $table->boolean('singleton')->default(true)->unique(); // one row only
            $table->string('legal_name', 150);
            $table->string('abn', 11);
            $table->string('address', 300);
            $table->string('email', 150);
            $table->string('phone', 30)->nullable();
            $table->string('payment_details', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_counters', function (Blueprint $table) {
            $table->id();
            $table->string('series', 20)->unique();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
        });

        DB::table('invoice_counters')->insert([
            ['series' => 'invoice', 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['series' => 'credit_note', 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('status', 10);
            $table->string('number', 20)->nullable()->unique();
            $table->date('billing_day');
            $table->unsignedBigInteger('contract_version_id');
            $table->unsignedBigInteger('credits_invoice_id')->nullable();
            $table->string('credit_reason', 10)->nullable();
            $table->string('buyer_name', 255);
            $table->string('recipient_name', 100)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(14);
            $table->date('issued_on')->nullable();
            $table->date('due_on')->nullable();
            $table->bigInteger('total_cents')->default(0);
            $table->bigInteger('gst_cents')->default(0);
            $table->jsonb('seller')->nullable();
            $table->string('pdf_path', 255)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->boolean('do_not_bill_again')->default(false);
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'invoices_contract_id_key');
            $table->index(['contract_id', 'status']);
            $table->foreign(['contract_id', 'contract_version_id'], 'invoices_contract_version_fk')
                ->references(['contract_id', 'id'])->on('contract_versions')->restrictOnDelete();
            $table->foreign(['contract_id', 'credits_invoice_id'], 'invoices_contract_credits_fk')
                ->references(['contract_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_line_id');
            $table->unsignedBigInteger('credits_line_id')->nullable(); // credit notes: the invoice line being credited
            $table->string('line_type', 10);
            $table->string('description', 255);
            $table->unsignedSmallInteger('units');
            $table->unsignedInteger('unit_price_cents');
            $table->bigInteger('total_cents');
            $table->bigInteger('gst_cents');
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'invoice_lines_contract_id_key');
            $table->index('invoice_id');
            $table->index('order_line_id');
            $table->foreign(['contract_id', 'invoice_id'], 'invoice_lines_contract_invoice_fk')
                ->references(['contract_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id', 'order_line_id'], 'invoice_lines_contract_order_line_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
            $table->foreign(['contract_id', 'credits_line_id'], 'invoice_lines_contract_credits_fk')
                ->references(['contract_id', 'id'])->on('invoice_lines')->restrictOnDelete();
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->string('kind', 10);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('reverses_payment_id')->nullable()->unique();
            $table->date('paid_on');
            $table->string('reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('recorded_by_staff_id')->nullable();
            $table->string('recorded_by_label', 150);
            $table->timestamps();

            $table->unique(['contract_id', 'id'], 'invoice_payments_contract_id_key');
            $table->index('invoice_id');
            $table->foreign(['contract_id', 'invoice_id'], 'invoice_payments_contract_invoice_fk')
                ->references(['contract_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['contract_id', 'reverses_payment_id'], 'invoice_payments_contract_reverses_fk')
                ->references(['contract_id', 'id'])->on('invoice_payments')->restrictOnDelete();
        });

        Schema::create('invoice_write_offs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_line_id');
            $table->unsignedSmallInteger('units');
            $table->unsignedBigInteger('cents');
            $table->string('reason', 500);
            $table->timestamps();

            $table->index('order_line_id');
            $table->foreign(['contract_id', 'invoice_id'], 'invoice_write_offs_contract_invoice_fk')
                ->references(['contract_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['contract_id', 'order_id', 'order_line_id'], 'invoice_write_offs_contract_order_line_fk')
                ->references(['contract_id', 'order_id', 'id'])->on('lunar_order_lines')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            alter table invoices add constraint invoices_kind_status_check check (
                (kind = 'invoice' and status in ('draft', 'sent', 'void', 'discarded'))
                or (kind = 'credit_note' and status in ('draft', 'issued')));
            alter table invoices add constraint invoices_number_check check (
                (status in ('draft', 'discarded') and number is null) or (status not in ('draft', 'discarded') and number is not null));
            alter table invoices add constraint invoices_credit_check check (
                (kind = 'credit_note' and credits_invoice_id is not null and credit_reason in ('void', 'return'))
                or (kind = 'invoice' and credits_invoice_id is null and credit_reason is null));
            alter table invoices add constraint invoices_totals_check check (total_cents >= 0 and gst_cents >= 0 and gst_cents <= total_cents);
            alter table invoice_lines add constraint invoice_lines_units_check check (units >= 1 and total_cents = units * unit_price_cents and gst_cents >= 0 and gst_cents <= total_cents);
            alter table invoice_lines add constraint invoice_lines_type_check check (line_type in ('product', 'decoration', 'freight', 'adjustment'));
            alter table invoice_payments add constraint invoice_payments_kind_check check (
                (kind = 'payment' and reverses_payment_id is null) or (kind = 'reversal' and reverses_payment_id is not null));
            alter table invoice_payments add constraint invoice_payments_amount_check check (amount_cents >= 1);
            alter table invoice_write_offs add constraint invoice_write_offs_units_check check (units >= 1);
            alter table invoice_counters add constraint invoice_counters_series_check check (series in ('invoice', 'credit_note'));

            -- One draft per contract per billing day.
            create unique index invoices_one_draft_per_day on invoices (contract_id, billing_day) where kind = 'invoice' and status = 'draft';

            -- A sent or issued invoice is locked. Only a void (sent to void), the email time and the void
            -- details may change. Invoices are never deleted or truncated.
            create or replace function invoices_locked() returns trigger language plpgsql as $$
            declare
                mutable text[] := array['status', 'void_reason', 'voided_at', 'do_not_bill_again', 'emailed_at', 'updated_at'];
            begin
                if tg_op = 'DELETE' then
                    raise exception 'invoices are never deleted';
                end if;
                if old.status in ('discarded', 'void', 'issued') then
                    raise exception 'a % invoice cannot change', old.status;
                end if;
                if old.status = 'sent' then
                    if (to_jsonb(new) - mutable) is distinct from (to_jsonb(old) - mutable) then
                        raise exception 'a sent invoice is locked: its numbers, lines and totals cannot change';
                    end if;
                    if new.status not in ('sent', 'void') then
                        raise exception 'a sent invoice can only be voided';
                    end if;
                end if;
                if old.status = 'draft' and new.status not in ('draft', 'sent', 'issued', 'discarded') then
                    raise exception 'a draft can only be sent, issued or discarded';
                end if;
                return new;
            end
            $$;
            create trigger invoices_locked before update or delete on invoices
                for each row execute function invoices_locked();

            -- Lines change only while their invoice is a draft.
            create or replace function invoice_lines_locked() returns trigger language plpgsql as $$
            declare
                parent_status text;
            begin
                if tg_op in ('UPDATE', 'DELETE') then
                    select status into parent_status from invoices where id = old.invoice_id;
                    if parent_status is distinct from 'draft' then
                        raise exception 'the lines of a sent invoice cannot change';
                    end if;
                end if;
                if tg_op in ('INSERT', 'UPDATE') then
                    select status into parent_status from invoices where id = new.invoice_id;
                    if parent_status is distinct from 'draft' then
                        raise exception 'the lines of a sent invoice cannot change';
                    end if;
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end
            $$;
            create trigger invoice_lines_locked before insert or update or delete on invoice_lines
                for each row execute function invoice_lines_locked();

            -- Payments and write-offs are add-only. A payment cannot take an invoice past its total less its issued adjustment notes,
            -- and a reversal must match its payment.
            create or replace function invoice_money_append_only() returns trigger language plpgsql as $$
            declare
                invoice_total bigint;
                invoice_status text;
                paid bigint;
                credited bigint;
                original invoice_payments%rowtype;
            begin
                if tg_op <> 'INSERT' then
                    raise exception 'payments and write-offs are add-only';
                end if;
                if tg_table_name = 'invoice_payments' then
                    select total_cents, status into invoice_total, invoice_status from invoices where id = new.invoice_id for update;
                    if invoice_status is distinct from 'sent' then
                        raise exception 'only a sent invoice takes payments';
                    end if;
                    if new.kind = 'payment' then
                        select coalesce(sum(case when kind = 'payment' then amount_cents else -amount_cents end), 0) into paid
                            from invoice_payments where invoice_id = new.invoice_id;
                        select coalesce(sum(total_cents), 0) into credited
                            from invoices where credits_invoice_id = new.invoice_id and kind = 'credit_note' and status = 'issued';
                        if paid + new.amount_cents > invoice_total - credited then
                            raise exception 'a payment cannot be more than the balance';
                        end if;
                    else
                        select * into original from invoice_payments where id = new.reverses_payment_id;
                        if original.id is null or original.kind <> 'payment' or original.invoice_id <> new.invoice_id or original.amount_cents <> new.amount_cents then
                            raise exception 'a reversal must undo one payment of the same invoice, in full';
                        end if;
                    end if;
                end if;
                return new;
            end
            $$;
            create trigger invoice_payments_append_only before insert or update or delete on invoice_payments
                for each row execute function invoice_money_append_only();
            create trigger invoice_write_offs_append_only before insert or update or delete on invoice_write_offs
                for each row execute function invoice_money_append_only();

            create or replace function invoice_tables_no_truncate() returns trigger language plpgsql as $$
            begin
                raise exception 'invoice records are never deleted';
            end
            $$;
            create trigger invoices_no_truncate before truncate on invoices for each statement execute function invoice_tables_no_truncate();
            create trigger invoice_payments_no_truncate before truncate on invoice_payments for each statement execute function invoice_tables_no_truncate();
            create trigger invoice_write_offs_no_truncate before truncate on invoice_write_offs for each statement execute function invoice_tables_no_truncate();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists invoice_write_offs_no_truncate on invoice_write_offs;
            drop trigger if exists invoice_payments_no_truncate on invoice_payments;
            drop trigger if exists invoices_no_truncate on invoices;
            drop function if exists invoice_tables_no_truncate();
            drop trigger if exists invoice_write_offs_append_only on invoice_write_offs;
            drop trigger if exists invoice_payments_append_only on invoice_payments;
            drop function if exists invoice_money_append_only();
            drop trigger if exists invoice_lines_locked on invoice_lines;
            drop function if exists invoice_lines_locked();
            drop trigger if exists invoices_locked on invoices;
            drop function if exists invoices_locked();
            SQL);

        Schema::dropIfExists('invoice_write_offs');
        Schema::dropIfExists('invoice_payments');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_counters');
        Schema::dropIfExists('business_details');
    }
};
