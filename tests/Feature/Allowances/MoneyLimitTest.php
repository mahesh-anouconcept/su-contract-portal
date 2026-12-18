<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRequests;
use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Models\AllowanceAccount;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\OrderDetail;
use App\Orders\Checkout;
use App\Orders\OrderExits;
use App\Orders\OrderRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A limit counted in money (owner decision 16/12: allowances are items AND money). One money group a contract, an amount in cents for each
 * person for each period, reserved one entry per unit at the unit's price, given back like items, and spent together with an items limit.
 * Prices: a Polo is $11.00 and a Cap $5.50, GST included. The shop world's "Tops" group counts Polos (2 a person).
 */

/** The East user starts the money account, then orders through the real cart and checkout. */
function moneyOrder(array $w, array $lines): OrderDetail
{
    foreach ($lines as [$variant, $quantity]) {
        stockCart($w['eastUser'], $variant, $quantity);
    }

    actAs($w['eastUser']);

    return app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], (string) Str::uuid());
}

/** A shop world with a money limit of $cents, started for the East people. */
function moneyWorld(int $cents, array $whoPays = ['payer_model' => 'allowance', 'card_extras_allowed' => true], int $items = 2): array
{
    $w = shopWorld($whoPays, ['mode' => 'none'], $items);
    $w['money'] = moneyLimit($cents);

    foreach (['eastUser', 'westUser', 'eastAdmin', 'owner'] as $who) {
        app(Allowances::class)->start($w[$who]);
    }

    return $w;
}

describe('set-up', function () {
    it('makes one money group with no products, and rules in cents', function () {
        $w = shopWorld();
        $staff = signedIn(staffWith(['Update:Contract']));
        $rules = app(AllowanceRules::class);

        $group = $rules->saveGroup(null, 'Spending limit', [], $staff, AllowanceGroup::MONEY);
        $rules->saveRules($group, [['kind' => 'replacement', 'amount_cents' => 25000], ['kind' => 'replacement', 'amount_cents' => 40000, 'job_role' => 'Chef']], $staff);

        expect($group->fresh()->isMoney())->toBeTrue()->and($rules->moneyGroup())->toBe($group->id)
            ->and(AllowanceRule::query()->where('allowance_group_id', $group->id)->orderBy('id')->pluck('amount_cents')->all())->toBe([25000, 40000])
            ->and(AllowanceRule::query()->where('allowance_group_id', $group->id)->pluck('quantity')->unique()->all())->toBe([0]);

        // Members get the money in their account with the starter grant.
        app(Allowances::class)->start($w['eastUser']);
        $account = AllowanceAccount::query()->where('membership_id', $w['eastUser']->id)->where('allowance_group_id', $group->id)->sole();
        expect(app(Allowances::class)->available($account->id))->toBe(25000);
    });

    it('refuses products on a money group, a second money group, a changed unit, a bad amount and anyone without the set-up permission', function () {
        $w = shopWorld();
        $staff = signedIn(staffWith(['Update:Contract']));
        $rules = app(AllowanceRules::class);
        $group = $rules->saveGroup(null, 'Spending limit', [], $staff, AllowanceGroup::MONEY);

        expect(fn () => $rules->saveGroup(null, 'Other', [$w['capProduct']], $staff, AllowanceGroup::MONEY))->toThrow(AllowanceRefused::class, 'covers every product')
            ->and(fn () => $rules->saveGroup(null, 'Second', [], $staff, AllowanceGroup::MONEY))->toThrow(AllowanceRefused::class, 'already has a money limit')
            ->and(fn () => $rules->saveGroup($group, 'Spending limit', [], $staff, AllowanceGroup::ITEMS))->toThrow(AllowanceRefused::class, 'can’t change')
            ->and(fn () => $rules->saveGroup($w['group'], 'Tops', [$w['topsProduct']], $staff, AllowanceGroup::MONEY))->toThrow(AllowanceRefused::class, 'can’t change');

        foreach ([-1, 100_000_001, 'abc', 12.5] as $bad) {
            expect(fn () => $rules->saveRules($group, [['kind' => 'replacement', 'amount_cents' => $bad]], $staff))->toThrow(AllowanceRefused::class);
        }

        $reader = signedIn(staffWith(['ViewAny:Contract']));
        $before = allowanceData();
        expect(fn () => $rules->saveGroup(null, 'Nope', [], $reader, AllowanceGroup::ITEMS))->toThrow(AuthorizationException::class)
            ->and(fn () => $rules->saveRules($group, [['kind' => 'replacement', 'amount_cents' => 1]], $reader))->toThrow(AuthorizationException::class)
            ->and(allowanceData())->toBe($before);
    });

    it('refuses a client request for a money limit, which could never be applied', function () {
        $w = moneyWorld(5000);
        $admin = allowanceAdmin($w);
        actAs($admin);
        $before = allowanceData();

        expect(fn () => app(AllowanceRequests::class)->request($w['eastUser'], $w['money']->id, 5, 'Needs more', null, $admin))->toThrow(AllowanceRefused::class, 'spending limit')
            ->and(allowanceData())->toBe($before);
    });

    it('refuses to adjust a money limit by hand', function () {
        $w = moneyWorld(5000);
        $staff = signedIn(staffWith(['Adjust:Allowance']));

        expect(fn () => app(Allowances::class)->adjust($w['eastUser'], $w['money']->id, 5, 'Extra', 'Client HR', null, $staff))->toThrow(AllowanceRefused::class, 'money limit');
    });
});

describe('an order against a money limit', function () {
    it('funds whole units while the money lasts, reserves one entry per unit at the unit price, and the card pays the rest', function () {
        $w = moneyWorld(1500);
        $order = moneyOrder($w, [[$w['cap'], 4]]); // $5.50 a Cap: two fit in $15.00

        expect([$order->employer_total_cents, $order->card_total_cents])->toBe([1100, 1100])
            ->and(figures($w['eastUser'], $w['money']))->toBe([400, 1100, 0]);
        $entries = AllowanceEntry::query()->where('type', AllowanceEntry::RESERVE)->orderBy('id')->get();
        expect($entries->pluck('quantity')->all())->toBe([-550, -550])
            ->and($entries->pluck('allowance_account_id')->unique()->count())->toBe(1);

        // The next Cap does not fit in the $4.00 left: all by card, nothing more reserved.
        $second = moneyOrder($w, [[$w['cap'], 1]]);
        expect([$second->employer_total_cents, $second->card_total_cents])->toBe([0, 550])
            ->and(AllowanceEntry::query()->where('type', AllowanceEntry::RESERVE)->count())->toBe(2);
    });

    it('spends an items limit and the money limit together: both must have enough', function () {
        $w = moneyWorld(1500); // 2 Polos from Tops, and $15.00
        $order = moneyOrder($w, [[$w['tops'], 3]]); // $11.00 each: money pays one, items would pay two

        expect([$order->employer_total_cents, $order->card_total_cents])->toBe([1100, 2200])
            ->and(figures($w['eastUser'], $w['money']))->toBe([400, 1100, 0])
            ->and(figures($w['eastUser'], $w['group']))->toBe([1, 1, 0]);
    });

    it('gives both back when the order is cancelled, and a second cancel changes nothing', function () {
        $w = moneyWorld(5000);
        $order = moneyOrder($w, [[$w['tops'], 2], [$w['cap'], 2]]); // Polos use Tops and money, Caps use money: $22.00 + $11.00 = $33.00

        expect([$order->employer_total_cents, $order->card_total_cents])->toBe([3300, 0])
            ->and(figures($w['eastUser'], $w['money']))->toBe([1700, 3300, 0])
            ->and(figures($w['eastUser'], $w['group']))->toBe([0, 2, 0]);

        expect(app(OrderExits::class)->cancel($order->order_id, $w['eastUser'], 'Changed my mind'))->toBeTrue();
        expect(figures($w['eastUser'], $w['money']))->toBe([5000, 0, 0])->and(figures($w['eastUser'], $w['group']))->toBe([2, 0, 0]);

        $before = allowanceData();
        expect(app(OrderExits::class)->cancel($order->order_id, $w['eastUser'], 'Again'))->toBeFalse()->and(allowanceData())->toBe($before);
    });

    it('does not apply a money limit where the company pays everything or each person pays', function () {
        foreach ([['payer_model' => 'employer', 'card_extras_allowed' => false], ['payer_model' => 'person', 'card_extras_allowed' => true]] as $payer) {
            $w = moneyWorld(500, $payer); // $5.00, less than one Polo

            $order = moneyOrder($w, [[$w['cap'], 2]]);
            $employer = $payer['payer_model'] === 'employer';

            expect([$order->employer_total_cents, $order->card_total_cents])->toBe($employer ? [1100, 0] : [0, 1100])
                ->and(AllowanceEntry::query()->where('type', AllowanceEntry::RESERVE)->where('quantity', '<', -1)->exists())->toBeFalse();
        }
    });

    it('stops an order that does not fit when the contract has no card', function () {
        $w = moneyWorld(600, ['payer_model' => 'allowance', 'card_extras_allowed' => false]);

        expect(fn () => moneyOrder($w, [[$w['cap'], 2]]))->toThrow(OrderRefused::class, 'over your spending limit')
            ->and(DB::table('lunar_orders')->count())->toBe(0)
            ->and(figures($w['eastUser'], $w['money']))->toBe([600, 0, 0]);
    });

    it('lets only one of two orders spend the last of the money: the second is refused and nothing is double-spent', function () {
        $w = moneyWorld(1100, ['payer_model' => 'allowance', 'card_extras_allowed' => false]); // exactly one Polo
        $first = moneyOrder($w, [[$w['tops'], 1]]);

        // The second order is placed after the first reserved the last $11.00, under the same account lock: it is refused whole.
        expect($first->employer_total_cents)->toBe(1100)
            ->and(fn () => moneyOrder($w, [[$w['tops'], 1]]))->toThrow(OrderRefused::class, 'over your spending limit')
            ->and(figures($w['eastUser'], $w['money']))->toBe([0, 1100, 0])
            ->and(AllowanceEntry::query()->where('type', AllowanceEntry::RESERVE)->whereHas('account', fn ($account) => $account->where('allowance_group_id', $w['money']->id))->count())->toBe(1)
            ->and(DB::table('lunar_orders')->count())->toBe(1);

        // And straight at the ledger: a second reservation of the same money for another line is refused by the availability check.
        $line = DB::table('lunar_order_lines')->orderBy('id')->first();
        expect(fn () => app(Allowances::class)->reserveLines([['line' => $line->id, 'group' => $w['money']->id, 'quantity' => (int) $line->quantity, 'membership' => $w['eastUser']->id]]))->toThrow(AllowanceRefused::class);
    });

    it('gives each person the amount their rule says, the most specific rule first', function () {
        $w = shopWorld();
        $w['money'] = moneyLimit(0, [['kind' => 'replacement', 'amount_cents' => 1000], ['kind' => 'replacement', 'amount_cents' => 9000, 'job_role' => 'Chef']]);
        $w['eastUser']->forceFill(['job_role' => 'Chef'])->save();
        app(Allowances::class)->start($w['eastUser']);
        app(Allowances::class)->start($w['westUser']);

        expect(figures($w['eastUser'], $w['money'])[0])->toBe(9000)->and(figures($w['westUser'], $w['money'])[0])->toBe(1000);
    });

    it('moves an unused limit on at the reset, so the new period never gains the old money', function () {
        $w = moneyWorld(5000);
        moneyOrder($w, [[$w['cap'], 2]]);
        $this->travel(13)->months();
        app(Allowances::class)->runResets();

        expect(figures($w['eastUser'], $w['money']))->toBe([5000, 1100, 0]);
    });
});

describe('two clients', function () {
    it('never uses, reads or changes another contract’s money limit', function () {
        $a = moneyWorld(1500);
        $contractA = $a['contract'];
        $moneyA = $a['money'];
        $accountA = AllowanceAccount::query()->where('allowance_group_id', $moneyA->id)->first();

        $b = shopWorld();
        $b['money'] = moneyLimit(99900, name: 'Spending limit');
        app(Allowances::class)->start($b['eastUser']);
        $staff = signedIn(staffWith(['Update:Contract']));
        $rules = app(AllowanceRules::class);

        // Inside contract B, contract A's group, rules and accounts are not found: not for reading, changing or reserving against.
        expect(fn () => AllowanceGroup::query()->findOrFail($moneyA->id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $rules->saveRules($moneyA, [['kind' => 'replacement', 'amount_cents' => 1]], $staff))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $rules->deleteGroup($moneyA, $staff))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(Allowances::class)->lockAccounts([$accountA->id]))->toThrow(ModelNotFoundException::class)
            ->and($rules->moneyGroup())->toBe($b['money']->id);

        // An order in B is never limited by A's $15.00: B's own limit ($999.00) decides.
        $order = moneyOrder($b, [[$b['cap'], 4]]);
        expect($order->employer_total_cents)->toBe(2200)
            ->and(figures($b['eastUser'], $b['money']))->toBe([97700, 2200, 0]);

        inContract($contractA, function () use ($moneyA, $a) {
            expect(figures($a['eastUser'], $moneyA))->toBe([1500, 0, 0])
                ->and(AllowanceEntry::query()->where('type', AllowanceEntry::RESERVE)->count())->toBe(0);
        });
    });
});
