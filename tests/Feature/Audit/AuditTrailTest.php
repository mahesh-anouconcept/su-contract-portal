<?php

use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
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

it('cannot read another contract’s audit rows', function () {
    inContract($this->b, fn () => Account::factory()->create());
    $foreignAuditId = DB::table('audits')->where('contract_id', $this->b->id)->value('id');

    inContract($this->a, function () use ($foreignAuditId) {
        expect(Audit::find($foreignAuditId))->toBeNull();
    });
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
        inContract($contract, fn () => Account::factory()->create());
    }

    expect(DB::table('audits')->count())->toBeGreaterThanOrEqual(4)
        ->and(Artisan::call('audit:verify'))->toBe(0);
});

it('detects a tampered audit row', function () {
    foreach ([$this->a, $this->b, $this->a] as $contract) {
        inContract($contract, fn () => Account::factory()->create());
    }
    $middle = DB::table('audits')->orderBy('id')->skip(1)->value('id');

    DB::statement('alter table audits disable trigger audits_no_update_delete');
    DB::table('audits')->where('id', $middle)->update(['new_values' => '{"name":"forged"}']);
    DB::statement('alter table audits enable trigger audits_no_update_delete');

    expect(Artisan::call('audit:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("row {$middle}");
});
