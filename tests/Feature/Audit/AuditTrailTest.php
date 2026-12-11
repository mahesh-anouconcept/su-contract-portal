<?php

use App\Exceptions\ContractMismatch;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Runs a statement in a savepoint and returns the database error message, or null if it succeeded. */
function dbRefusal(Closure $statement): ?string
{
    try {
        DB::transaction($statement);
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
}

/** An account in the contract: the head office the first time, a branch under it after that (one head office per contract). */
function accountInContract(Contract $contract): Account
{
    return inContract($contract, function () {
        $head = Account::query()->whereNull('parent_id')->first();

        return Account::factory()->create(['parent_id' => $head?->id]);
    });
}

beforeEach(function () {
    $this->a = Contract::factory()->create();
    $this->b = Contract::factory()->create();
});

it('records before and after values, tied to the record’s contract', function () {
    $account = inContract($this->a, fn () => Account::factory()->create(['name' => 'Before']));
    inContract($this->a, fn () => $account->update(['name' => 'After']));

    $audits = inContract($this->a, fn () => Audit::where('auditable_type', Account::class)->orderBy('id')->get());

    expect($audits)->toHaveCount(2)
        ->and($audits[0]->event)->toBe('created')
        ->and($audits[1]->event)->toBe('updated')
        ->and($audits[1]->old_values)->toBe(['name' => 'Before'])
        ->and($audits[1]->new_values)->toBe(['name' => 'After'])
        ->and($audits->pluck('contract_id')->unique()->all())->toBe([$this->a->id]);
});

it('records the full before-image when deleting a partly loaded record', function () {
    $account = inContract($this->a, fn () => Account::factory()->create(['name' => 'Full name']));

    inContract($this->a, fn () => Account::select('id', 'contract_id')->findOrFail($account->id)->delete());

    $deleted = inContract($this->a, fn () => Audit::where('event', 'deleted')->firstOrFail());
    expect($deleted->old_values)->toMatchArray(['name' => 'Full name', 'who_orders' => 'people']);
});

it('cannot read another contract’s audit rows', function () {
    inContract($this->b, fn () => Account::factory()->create());
    $foreignAuditId = DB::table('audits')->where('contract_id', $this->b->id)->value('id');

    inContract($this->a, function () use ($foreignAuditId) {
        expect(Audit::find($foreignAuditId))->toBeNull();
    });
});

it('refuses reloading another contract’s audit row', function () {
    inContract($this->b, fn () => Account::factory()->create());
    $foreign = inContract($this->b, fn () => Audit::firstOrFail());

    inContract($this->a, fn () => $foreign->fresh());
})->throws(ContractMismatch::class);

it('keeps the chain valid when contract_id arrives as a padded string', function () {
    inContract($this->a, fn () => (new Account)->forceFill(['name' => 'Import', 'contract_id' => '00'.$this->a->id])->save());

    expect(Artisan::call('audit:verify'))->toBe(0);
});

it('refuses changing or deleting audit rows through the model', function (string $action) {
    inContract($this->a, fn () => Account::factory()->create());
    $audit = inContract($this->a, fn () => Audit::firstOrFail());

    inContract($this->a, fn () => $action === 'update' ? $audit->update(['event' => 'forged']) : $audit->delete());
})->with(['update', 'delete'])->throws(LogicException::class, 'append-only');

it('refuses UPDATE, DELETE and TRUNCATE on audits in the database, even for the owner', function () {
    inContract($this->a, fn () => Account::factory()->create());

    expect(dbRefusal(fn () => DB::table('audits')->update(['event' => 'forged'])))->toContain('append-only')
        ->and(dbRefusal(fn () => DB::table('audits')->delete()))->toContain('append-only')
        ->and(dbRefusal(fn () => DB::table('audits')->truncate()))->toContain('append-only');
});

it('gives the app role no UPDATE or DELETE on audits and no way to disable the triggers', function () {
    inContract($this->a, fn () => Account::factory()->create());

    $asAppRole = fn (Closure $statement) => dbRefusal(function () use ($statement) {
        DB::statement('set local role su_app_test');
        $statement();
    });

    expect($asAppRole(fn () => DB::table('audits')->update(['event' => 'forged'])))->toContain('permission denied')
        ->and($asAppRole(fn () => DB::table('audits')->delete()))->toContain('permission denied')
        ->and($asAppRole(fn () => DB::statement('alter table audits disable trigger audits_no_update_delete')))->toContain('must be owner')
        ->and($asAppRole(fn () => DB::table('audits')->count()))->toBeNull();
});

it('chains audits across contracts into one verifiable chain', function () {
    foreach ([$this->a, $this->b, $this->a, $this->b] as $contract) {
        accountInContract($contract);
    }

    expect(DB::table('audits')->count())->toBeGreaterThanOrEqual(4)
        ->and(Artisan::call('audit:verify'))->toBe(0);
});

it('holds the chain head lock until the writing transaction ends, so a second writer cannot fork it', function () {
    // The test runs in an open transaction that has just appended an audit row.
    inContract($this->a, fn () => Account::factory()->create());

    config(['database.connections.second_writer' => config('database.connections.pgsql')]);
    $second = DB::connection('second_writer');
    $second->statement("set lock_timeout = '200ms'");

    expect(fn () => $second->table('audit_chain_head')->where('id', 1)->lockForUpdate()->value('hash'))
        ->toThrow(QueryException::class, 'lock timeout');

    $second->disconnect();
});

it('detects a tampered audit row', function () {
    foreach ([$this->a, $this->b, $this->a] as $contract) {
        accountInContract($contract);
    }
    $middle = DB::table('audits')->orderBy('id')->skip(1)->value('id');

    DB::statement('alter table audits disable trigger audits_no_update_delete');
    DB::table('audits')->where('id', $middle)->update(['new_values' => '{"name":"forged"}']);
    DB::statement('alter table audits enable trigger audits_no_update_delete');

    expect(Artisan::call('audit:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("row {$middle}");
});

it('detects rows removed from the end of the chain', function () {
    accountInContract($this->a);
    accountInContract($this->a);
    $last = DB::table('audits')->max('id');

    DB::statement('alter table audits disable trigger audits_no_update_delete');
    DB::table('audits')->where('id', $last)->delete();
    DB::statement('alter table audits enable trigger audits_no_update_delete');

    expect(Artisan::call('audit:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('removed from the end');
});
