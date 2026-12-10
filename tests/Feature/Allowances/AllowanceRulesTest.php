<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Lunar\Models\Product;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\AllowanceSettings;
use App\Models\Audit;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->w = clientWorld();
    $this->rules = app(AllowanceRules::class);
    $this->tops = allowanceGroup('Tops', [], []);
    $this->staff = signedIn(staffWith(['Update:Contract']));
});

/** A person in the east branch with these details. */
function personWith(array $details): Membership
{
    $person = clientMember(test()->w['east'], test()->w['userRole']);
    $person->forceFill($details)->save();

    return $person->fresh();
}

describe('rule priority', function () {
    beforeEach(function () {
        $this->rules->saveRules($this->tops, [
            ['kind' => 'replacement', 'quantity' => 2],
            ['kind' => 'replacement', 'quantity' => 3, 'department' => 'Nursing'],
            ['kind' => 'replacement', 'quantity' => 4, 'department' => 'Nursing', 'job_role' => 'Nurse'],
            ['kind' => 'replacement', 'quantity' => 6, 'department' => 'Kitchen'],
        ], $this->staff);
    });

    it('uses the most specific matching rule, then the contract default', function () {
        $quantity = fn (array $details) => $this->rules->quantityFor(personWith($details), $this->tops->id, 'replacement');

        expect($quantity(['department' => 'Nursing', 'job_role' => 'Nurse']))->toBe(4)
            ->and($quantity(['department' => 'Nursing', 'job_role' => 'Cleaner']))->toBe(3)
            ->and($quantity(['department' => 'Kitchen', 'job_role' => 'Nurse']))->toBe(6)
            ->and($quantity(['department' => 'Office']))->toBe(2);
    });

    it('gives 0 when no rule matches, and the starter grant falls back to the replacement rule', function () {
        $this->rules->saveRules($this->tops, [['kind' => 'replacement', 'quantity' => 3, 'department' => 'Nursing']], $this->staff);

        expect($this->rules->quantityFor(personWith(['department' => 'Office']), $this->tops->id, 'replacement'))->toBe(0)
            ->and($this->rules->quantityFor(personWith(['department' => 'Nursing']), $this->tops->id, 'starter'))->toBe(3);
    });

    it('adds an individual adjustment on top of the rule', function () {
        $person = personWith(['department' => 'Nursing']);
        app(Allowances::class)->start($person);
        app(Allowances::class)->adjust($person, $this->tops->id, 2, 'Extra shifts', 'Site manager', null, signedIn(staffWith(['Adjust:Allowance'])));

        expect(figures($person, $this->tops))->toBe([5, 0, 0]);
    });
});

describe('publishing rules', function () {
    it('refuses two rules of the same specificity that could both match one person, and changes nothing', function () {
        $this->rules->saveRules($this->tops, [['kind' => 'replacement', 'quantity' => 2]], $this->staff);
        $before = allowanceData();

        expect(fn () => $this->rules->saveRules($this->tops, [
            ['kind' => 'replacement', 'quantity' => 3, 'department' => 'Nursing'],
            ['kind' => 'replacement', 'quantity' => 5, 'account_id' => $this->w['east']->id],
        ], $this->staff))->toThrow(AllowanceRefused::class, 'the replacement rule for department Nursing and the replacement rule for site East')
            ->and(allowanceData())->toBe($before);
    });

    it('allows rules that can never match the same person, or differ in kind or specificity', function () {
        $this->rules->saveRules($this->tops, [
            ['kind' => 'replacement', 'quantity' => 3, 'department' => 'Nursing'],
            ['kind' => 'replacement', 'quantity' => 4, 'department' => 'Kitchen'],
            ['kind' => 'starter', 'quantity' => 6, 'department' => 'Nursing'],
            ['kind' => 'replacement', 'quantity' => 5, 'department' => 'Nursing', 'account_id' => $this->w['east']->id],
        ], $this->staff);

        expect(AllowanceRule::query()->count())->toBe(4);
    });

    it('refuses an identical pair, and the database refuses a duplicate too', function () {
        expect(fn () => $this->rules->saveRules($this->tops, [['kind' => 'starter', 'quantity' => 1], ['kind' => 'starter', 'quantity' => 2]], $this->staff))
            ->toThrow(AllowanceRefused::class, 'the starter rule for everyone and the starter rule for everyone');

        allowanceGroup('Pants', [], [['kind' => 'starter', 'quantity' => 1]]);
        expect(fn () => allowanceGroup('Pants 2', [], [['kind' => 'starter', 'quantity' => 1], ['kind' => 'starter', 'quantity' => 1]]))->toThrow(UniqueConstraintViolationException::class);
    });

    it('checks the whole contract before publishing (task 8)', function () {
        allowanceGroup('Pants', [], [['kind' => 'replacement', 'quantity' => 1, 'job_role' => 'Nurse'], ['kind' => 'replacement', 'quantity' => 2, 'department' => 'Nursing']]);

        expect(fn () => $this->rules->assertPublishable())->toThrow(AllowanceRefused::class, 'job role Nurse');
    });

    it('validates each rule', function (array $rule, string $message) {
        expect(fn () => $this->rules->saveRules($this->tops, [$rule], $this->staff))->toThrow(AllowanceRefused::class, $message);
    })->with([
        'unknown kind' => [['kind' => 'bonus', 'quantity' => 1], 'starter or a replacement'],
        'negative' => [['kind' => 'starter', 'quantity' => -1], 'between 0 and 999'],
        'too many' => [['kind' => 'starter', 'quantity' => 1000], 'between 0 and 999'],
        'fraction' => [['kind' => 'starter', 'quantity' => 1.5], 'between 0 and 999'],
        'long value' => [['kind' => 'starter', 'quantity' => 1, 'department' => str_repeat('x', 61)], '60 characters'],
    ]);
});

describe('groups and settings', function () {
    it('links only this contract’s products, each to one group', function () {
        $product = contractProduct();
        $group = $this->rules->saveGroup(null, 'Pants', [$product], $this->staff);
        $notSold = Product::factory()->create()->id;

        expect($group->products()->pluck('product_id')->all())->toBe([$product])
            ->and(fn () => $this->rules->saveGroup($this->tops, 'Tops', [$product], $this->staff))->toThrow(AllowanceRefused::class, 'one group only')
            ->and(fn () => $this->rules->saveGroup(null, 'Hats', [$notSold], $this->staff))->toThrow(AllowanceRefused::class, 'products this contract sells')
            ->and(fn () => $this->rules->saveGroup(null, 'tops', [], $this->staff))->toThrow(AllowanceRefused::class, 'already has this name');

        $this->rules->saveGroup($group, 'Trousers', [], $this->staff);
        expect($group->fresh()->name)->toBe('Trousers')->and($group->products()->count())->toBe(0);
    });

    it('deletes a group nobody has an allowance in, and refuses once someone does', function () {
        $empty = $this->rules->saveGroup(null, 'Hats', [], $this->staff);
        $this->rules->deleteGroup($empty, $this->staff);
        app(Allowances::class)->start($this->w['eastUser']);

        expect(AllowanceGroup::query()->whereKey($empty->id)->exists())->toBeFalse()
            ->and(fn () => $this->rules->deleteGroup($this->tops, $this->staff))->toThrow(AllowanceRefused::class, 'already have an allowance');
    });

    it('saves settings and refuses bad ones', function () {
        $this->rules->saveSettings('fixed_date', '2027-03-01', 18, 30, $this->staff);
        $settings = AllowanceSettings::current();

        expect([$settings->reset_basis, $settings->anchor_date->toDateString(), $settings->period_months, $settings->cover_window_days])->toBe(['fixed_date', '2027-03-01', 18, 30])
            ->and(fn () => $this->rules->saveSettings('fixed_date', null, 12, 60, $this->staff))->toThrow(AllowanceRefused::class, 'date periods start')
            ->and(fn () => $this->rules->saveSettings('fixed_date', '2027-02-30', 12, 60, $this->staff))->toThrow(AllowanceRefused::class, 'date periods start')
            ->and(fn () => $this->rules->saveSettings('anniversary', null, 9, 60, $this->staff))->toThrow(AllowanceRefused::class, '6, 12, 18, 24 or 36')
            ->and(fn () => $this->rules->saveSettings('anniversary', null, 12, 400, $this->staff))->toThrow(AllowanceRefused::class, 'between 0 and 365')
            ->and(fn () => $this->rules->saveSettings('weekly', null, 12, 60, $this->staff))->toThrow(AllowanceRefused::class, 'when allowances reset');
    });

    it('audits every set-up change under the contract', function () {
        $before = Audit::query()->where('contract_id', $this->w['contract']->id)->count();
        $this->rules->saveSettings('anniversary', null, 12, 60, $this->staff);
        $this->rules->saveRules($this->tops, [['kind' => 'starter', 'quantity' => 1]], $this->staff);

        expect(Audit::query()->where('contract_id', $this->w['contract']->id)->count())->toBe($before + 2)
            ->and(Audit::query()->latest('id')->first()->user_id)->toBe($this->staff->id);
    });
});

describe('who may set up allowances', function () {
    it('refuses staff without Update:Contract, without MFA, or not signed in, and changes nothing', function () {
        $adjuster = staffWith(['Adjust:Allowance']);
        $noMfa = staffMember(mfa: false, roles: [roleWith(['Update:Contract'])->name]);
        $other = staffWith(['Update:Contract']);
        $before = allowanceData();

        foreach ([$adjuster, $noMfa] as $who) {
            signedIn($who);
            expect(fn () => $this->rules->saveRules($this->tops, [['kind' => 'starter', 'quantity' => 9]], $who))->toThrow(AuthorizationException::class)
                ->and(fn () => $this->rules->saveGroup(null, 'Hats', [], $who))->toThrow(AuthorizationException::class)
                ->and(fn () => $this->rules->deleteGroup($this->tops, $who))->toThrow(AuthorizationException::class)
                ->and(fn () => $this->rules->saveSettings('anniversary', null, 6, 60, $who))->toThrow(AuthorizationException::class);
        }

        signedIn($this->staff);
        expect(fn () => $this->rules->saveGroup(null, 'Hats', [], $other))->toThrow(AuthorizationException::class)
            ->and(allowanceData())->toBe($before);
    });
});

describe('two contracts', function () {
    beforeEach(function () {
        $this->a = $this->w;
        $this->b = clientWorld();
        $this->theirGroup = allowanceGroup('Their tops', [$this->theirProduct = contractProduct()], []);
        app(ContractContext::class)->set($this->a['contract']);
    });

    it('cannot find or change another contract’s group by id', function () {
        $before = allowanceData();

        expect(AllowanceGroup::query()->find($this->theirGroup->id))->toBeNull()
            ->and(fn () => $this->rules->saveRules($this->theirGroup, [['kind' => 'starter', 'quantity' => 9]], $this->staff))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->rules->saveGroup($this->theirGroup, 'Mine now', [], $this->staff))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->rules->deleteGroup($this->theirGroup, $this->staff))->toThrow(ModelNotFoundException::class)
            ->and(allowanceData())->toBe($before);
    });

    it('cannot link another contract’s product or site', function () {
        expect(fn () => $this->rules->saveGroup($this->tops, 'Tops', [$this->theirProduct], $this->staff))->toThrow(AllowanceRefused::class, 'products this contract sells')
            ->and(fn () => $this->rules->saveRules($this->tops, [['kind' => 'starter', 'quantity' => 1, 'account_id' => $this->b['east']->id]], $this->staff))->toThrow(AllowanceRefused::class, 'this contract’s sites');
    });

    it('is refused by the database when forced', function () {
        $insert = fn (string $table, array $row) => rescue(fn () => DB::transaction(fn () => DB::table($table)->insert(['contract_id' => $this->a['contract']->id, ...$row])), fn (Throwable $e) => $e->getMessage(), false);

        expect($insert('allowance_group_products', ['allowance_group_id' => $this->tops->id, 'product_id' => $this->theirProduct]))->toContain('foreign key')
            ->and($insert('allowance_group_products', ['allowance_group_id' => $this->theirGroup->id, 'product_id' => $this->theirProduct]))->toContain('foreign key')
            ->and($insert('allowance_rules', ['allowance_group_id' => $this->tops->id, 'kind' => 'starter', 'quantity' => 1, 'account_id' => $this->b['east']->id]))->toContain('foreign key')
            ->and($insert('allowance_accounts', ['membership_id' => $this->b['eastUser']->id, 'allowance_group_id' => $this->tops->id, 'period_start' => '2026-01-01', 'period_end' => '2027-01-01']))->toContain('foreign key')
            ->and($insert('allowance_adjustment_requests', ['membership_id' => $this->b['eastUser']->id, 'allowance_group_id' => $this->tops->id, 'quantity' => 1, 'reason' => 'x', 'requested_by_membership_id' => $this->a['eastAdmin']->id]))->toContain('foreign key');
    });

    it('keeps each contract’s set-up to itself', function () {
        expect(AllowanceGroup::query()->pluck('name')->all())->toBe(['Tops'])
            ->and(inContract($this->b['contract'], fn () => AllowanceGroup::query()->pluck('name')->all()))->toBe(['Their tops']);
    });
});
