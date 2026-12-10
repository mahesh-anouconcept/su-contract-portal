<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12A: allowances, counted in items, and their add-only ledger.
 *
 * Every table is contract-owned, and every link to another contract-owned row is a composite
 * (contract_id, id) foreign key, so the database itself refuses a cross-contract link. There is
 * no balance column anywhere: a balance is always the sum of its ledger entries.
 *
 * allowance_entries is add-only at database level, like audits: triggers refuse UPDATE, DELETE
 * and TRUNCATE for every role, and the app's database role has no UPDATE, DELETE or TRUNCATE on
 * it. CHECK constraints tie each entry type to its sign, and partial unique indexes stop a unit
 * being reversed twice, a reset period being granted or expired twice, and a paid unit being
 * covered twice. The order line id has no foreign key yet: task 13A adds it with order lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The person's details the rules match on (owner default: stored on the membership, from the
        // contract's own lists once task 8's "Staff details to collect" block exists), and their
        // start date, which anchors anniversary resets.
        Schema::table('contract_user', function (Blueprint $table) {
            $table->date('started_on')->nullable();
            $table->string('department', 60)->nullable();
            $table->string('employment_type', 60)->nullable();
            $table->string('job_role', 60)->nullable();
        });

        Schema::create('allowance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->unique()->constrained()->restrictOnDelete();
            $table->string('reset_basis', 20)->default('anniversary');
            $table->date('anchor_date')->nullable();
            $table->unsignedSmallInteger('period_months')->default(12);
            $table->unsignedSmallInteger('cover_window_days')->default(60);
            $table->timestamps();
        });

        Schema::create('allowance_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
        });

        Schema::create('allowance_group_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('allowance_group_id');
            $table->unsignedBigInteger('product_id');
            $table->timestamps();

            $table->foreign(['contract_id', 'allowance_group_id'])->references(['contract_id', 'id'])->on('allowance_groups')->restrictOnDelete();
            // Only products this contract sells (6A's contract_products) can count against a group.
            $table->foreign(['contract_id', 'product_id'])->references(['contract_id', 'product_id'])->on('contract_products')->restrictOnDelete();
            // A product counts against one group only.
            $table->unique(['contract_id', 'product_id']);
            $table->index('allowance_group_id');
        });

        Schema::create('allowance_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('allowance_group_id');
            $table->string('kind', 12);
            $table->string('department', 60)->nullable();
            $table->string('employment_type', 60)->nullable();
            $table->string('job_role', 60)->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedSmallInteger('quantity');
            $table->timestamps();

            $table->foreign(['contract_id', 'allowance_group_id'])->references(['contract_id', 'id'])->on('allowance_groups')->restrictOnDelete();
            $table->foreign(['contract_id', 'account_id'])->references(['contract_id', 'id'])->on('accounts')->restrictOnDelete();
            $table->index('allowance_group_id');
        });

        Schema::create('allowance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('allowance_group_id');
            $table->date('period_start');
            $table->date('period_end'); // the first day of the next period
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->unique(['membership_id', 'allowance_group_id']);
            $table->foreign(['contract_id', 'membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'allowance_group_id'])->references(['contract_id', 'id'])->on('allowance_groups')->restrictOnDelete();
            $table->index(['contract_id', 'period_end']);
            $table->index('allowance_group_id');
        });

        Schema::create('allowance_adjustment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('allowance_group_id');
            $table->smallInteger('quantity');
            $table->string('reason', 500);
            $table->unsignedBigInteger('order_line_id')->nullable(); // "apply to paid order"
            $table->unsignedBigInteger('requested_by_membership_id');
            $table->string('status', 10)->default('pending');
            $table->foreignId('decided_by_staff_id')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->foreign(['contract_id', 'membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'requested_by_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->foreign(['contract_id', 'allowance_group_id'])->references(['contract_id', 'id'])->on('allowance_groups')->restrictOnDelete();
            $table->index(['contract_id', 'status']);
            $table->index('membership_id');
        });

        Schema::create('allowance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('allowance_account_id');
            $table->string('type', 10);
            $table->integer('quantity');
            $table->string('source', 20)->nullable();
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            $table->unsignedBigInteger('order_line_id')->nullable(); // foreign key added by task 13A
            $table->unsignedSmallInteger('unit_no')->nullable();
            $table->date('period_start'); // the account's period when the entry was posted
            $table->date('effective_on');
            $table->date('effective_until')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('requested_by', 120)->nullable();
            $table->unsignedBigInteger('adjustment_request_id')->nullable();
            $table->unsignedInteger('contract_version')->nullable(); // task 12C fills it
            $table->foreignId('actor_staff_id')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->unsignedBigInteger('actor_membership_id')->nullable();
            $table->timestamp('created_at');

            $table->unique(['contract_id', 'id']);
            $table->foreign(['contract_id', 'allowance_account_id'])->references(['contract_id', 'id'])->on('allowance_accounts')->restrictOnDelete();
            $table->foreign(['contract_id', 'reverses_entry_id'])->references(['contract_id', 'id'])->on('allowance_entries')->restrictOnDelete();
            $table->foreign(['contract_id', 'adjustment_request_id'])->references(['contract_id', 'id'])->on('allowance_adjustment_requests')->restrictOnDelete();
            $table->foreign(['contract_id', 'actor_membership_id'])->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
            $table->index('allowance_account_id');
            $table->index('order_line_id');
        });

        DB::unprepared(<<<'SQL'
            alter table allowance_settings add constraint allowance_settings_basis_check
                check (reset_basis in ('anniversary', 'fixed_date') and (reset_basis <> 'fixed_date' or anchor_date is not null));
            alter table allowance_settings add constraint allowance_settings_period_check check (period_months in (6, 12, 18, 24, 36));
            alter table allowance_settings add constraint allowance_settings_window_check check (cover_window_days between 0 and 365);
            create unique index allowance_groups_name_per_contract on allowance_groups (contract_id, lower(name));
            alter table allowance_rules add constraint allowance_rules_kind_check check (kind in ('starter', 'replacement'));
            alter table allowance_rules add constraint allowance_rules_quantity_check check (quantity <= 999);
            create unique index allowance_rules_one_per_match on allowance_rules
                (contract_id, allowance_group_id, kind, department, employment_type, job_role, account_id) nulls not distinct;
            alter table allowance_accounts add constraint allowance_accounts_period_check check (period_end > period_start);
            alter table allowance_adjustment_requests add constraint allowance_requests_status_check
                check (status in ('pending', 'approved', 'declined'));
            alter table allowance_adjustment_requests add constraint allowance_requests_quantity_check check (quantity <> 0 and quantity between -999 and 999);

            alter table allowance_entries add constraint allowance_entries_type_sign_check check (
                (type = 'grant' and quantity > 0 and source in ('start', 'reset'))
                or (type = 'expire' and quantity < 0 and source in ('reset', 'adjust_end', 'release_after_reset'))
                or (type = 'adjust' and quantity <> 0 and source is null and reason is not null and requested_by is not null)
                or (type in ('reserve', 'cover') and quantity = -1 and source is null)
                or (type in ('release', 'return') and quantity = 1 and source is null)
            );
            alter table allowance_entries add constraint allowance_entries_line_check
                check ((type in ('reserve', 'release', 'return', 'cover')) = (order_line_id is not null));
            alter table allowance_entries add constraint allowance_entries_unit_check
                check ((type = 'cover') = (unit_no is not null) and (unit_no is null or unit_no >= 1));
            alter table allowance_entries add constraint allowance_entries_reversal_check
                check ((type in ('release', 'return') or source in ('adjust_end', 'release_after_reset')) = (reverses_entry_id is not null));
            alter table allowance_entries add constraint allowance_entries_until_check
                check (effective_until is null or (type = 'adjust' and quantity > 0 and effective_until > effective_on));

            -- One reversal per unit, of any type: a unit can't be both released and returned.
            create unique index allowance_entries_one_reversal on allowance_entries (reverses_entry_id) where type in ('release', 'return');
            -- One expiry per ended adjustment, and per release or return that came after a reset.
            create unique index allowance_entries_one_linked_expire on allowance_entries (reverses_entry_id) where type = 'expire';
            -- A reset period is granted and expired once.
            create unique index allowance_entries_one_per_period on allowance_entries (allowance_account_id, period_start, type)
                where source in ('start', 'reset');
            -- Each unit of a paid line is covered once.
            create unique index allowance_entries_one_cover_per_unit on allowance_entries (order_line_id, unit_no) where type = 'cover';

            create or replace function allowance_entries_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'allowance entries are add-only';
            end
            $$;
            create trigger allowance_entries_no_update_delete before update or delete on allowance_entries
                for each row execute function allowance_entries_append_only();
            create trigger allowance_entries_no_truncate before truncate on allowance_entries
                for each statement execute function allowance_entries_append_only();

            -- A reversal must point at the right kind of entry on the same account (and the same line).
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

                return new;
            end
            $$;
            create trigger allowance_entries_reversal before insert on allowance_entries
                for each row execute function allowance_entries_check_reversal();
            SQL);

        $role = config('audit.app_role');

        if (is_string($role) && $role !== '') {
            $quoted = DB::getQueryGrammar()->wrap($role);
            DB::unprepared("revoke update, delete, truncate on allowance_entries from {$quoted};");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('allowance_entries');
        DB::unprepared(<<<'SQL'
            drop function if exists allowance_entries_check_reversal();
            drop function if exists allowance_entries_append_only();
            SQL);
        Schema::dropIfExists('allowance_adjustment_requests');
        Schema::dropIfExists('allowance_accounts');
        Schema::dropIfExists('allowance_rules');
        Schema::dropIfExists('allowance_group_products');
        Schema::dropIfExists('allowance_groups');
        Schema::dropIfExists('allowance_settings');
        Schema::table('contract_user', fn (Blueprint $table) => $table->dropColumn(['started_on', 'department', 'employment_type', 'job_role']));
    }
};
