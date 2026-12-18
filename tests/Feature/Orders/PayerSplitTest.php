<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\Allowances;
use App\Auth\ClientPermissions;
use App\Enums\Payer;
use App\Models\AllowanceEntry;
use App\Orders\OrderRefused;
use App\Orders\OrderSubmission;
use App\Orders\PayerSplit;
use App\Orders\PricedItem;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

/*
 * Who pays each line (plan, "Who pays each line"): decided on the server from server prices.
 */

function item(int $product, int $quantity, int $unit = 1100, int $gst = 100): PricedItem
{
    return new PricedItem($product, 'Polo shirt', $quantity, $unit, $gst);
}

beforeEach(function () {
    $this->w = orderWorld(legacy: true);
    $this->person = $this->w['eastUser'];
    $this->split = fn (array $items, $version = null) => app(PayerSplit::class)->plan($this->person, $items, $version ?? $this->w['version']);
});

describe('the split', function () {
    it('funds every unit from the allowance while it lasts', function () {
        $plan = ($this->split)([item($this->w['product'], 2)]);

        expect($plan)->toHaveCount(1)
            ->and($plan[0]->payer)->toBe(Payer::Employer)
            ->and($plan[0]->allowanceGroupId)->toBe($this->w['tops']->id)
            ->and($plan[0]->quantity)->toBe(2);
    });

    it('splits a quantity over the allowance into a funded line and a card line', function () {
        $plan = ($this->split)([item($this->w['product'], 3)]);

        expect($plan)->toHaveCount(2)
            ->and([$plan[0]->payer, $plan[0]->quantity, $plan[0]->allowanceGroupId])->toBe([Payer::Employer, 2, $this->w['tops']->id])
            ->and([$plan[1]->payer, $plan[1]->quantity, $plan[1]->allowanceGroupId])->toBe([Payer::Employee, 1, null]);
    });

    it('shares one allowance across items of the same group, in order', function () {
        $plan = ($this->split)([item($this->w['product'], 1), item($this->w['product'], 2)]);

        expect(array_map(fn ($line) => [$line->payer, $line->quantity], $plan))->toBe([
            [Payer::Employer, 1], [Payer::Employer, 1], [Payer::Employee, 1],
        ]);
    });

    it('counts units already reserved by another order as gone', function () {
        submitOrder($this->person, $this->person, [plannedLine($this->w['product'], 2, Payer::Employer, $this->w['tops']->id)]);
        $plan = ($this->split)([item($this->w['product'], 1)]);

        expect($plan[0]->payer)->toBe(Payer::Employee);
    });

    it('makes a product with no allowance group the person’s, when card extras are allowed', function () {
        $other = contractProduct();
        $plan = ($this->split)([item($other, 1)]);

        expect([$plan[0]->payer, $plan[0]->allowanceGroupId])->toBe([Payer::Employee, null]);
    });

    it('refuses card lines when the contract doesn’t allow card extras, saying what to remove', function () {
        $version = publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => false]), legacy: true);

        expect(fn () => ($this->split)([item($this->w['product'], 3)], $version))
            ->toThrow(OrderRefused::class, 'You have 2 left in your Tops allowance. Remove 1 Polo shirt to continue.');
    });

    it('refuses an item with no allowance group when card extras are off', function () {
        $version = publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => false]), legacy: true);

        expect(fn () => ($this->split)([item(contractProduct(), 1)], $version))->toThrow(OrderRefused::class, 'doesn’t allow paying by card');
    });

    it('lets the employer pay everything on a contract that says so (Manor Court style)', function () {
        $version = publishContractVersion(orderRuleParts(['payer_model' => 'employer', 'card_extras_allowed' => false]));
        $plan = ($this->split)([item($this->w['product'], 3), item(contractProduct(), 2)], $version);

        expect(array_map(fn ($line) => [$line->payer, $line->quantity, $line->allowanceGroupId], $plan))->toBe([
            [Payer::Employer, 2, $this->w['tops']->id], [Payer::Employer, 1, null], [Payer::Employer, 2, null],
        ])->and(PayerSplit::totals($plan)['card_cents'])->toBe(0);
    });

    it('treats a contract with no who-pays block as paying nothing by card', function () {
        // The builder requires the block, so only a version frozen below it lacks one.
        $version = publishSnapshotDirect(contractParts());

        expect(fn () => ($this->split)([item($this->w['product'], 3)], $version))->toThrow(OrderRefused::class);
    });

    it('adds up the employer total, the card total and the GST in whole cents', function () {
        $plan = ($this->split)([item($this->w['product'], 3, 1099, 99), item(contractProduct(), 2, 2500, 227)]);
        $totals = PayerSplit::totals($plan);

        expect($totals)->toBe([
            'employer_cents' => 2 * 1099,
            'card_cents' => 1099 + 2 * 2500,
            'gst_cents' => 3 * 99 + 2 * 227,
        ])->and($totals['employer_cents'] + $totals['card_cents'])->toBe(3 * 1099 + 2 * 2500);
    });

    it('refuses an empty order, a product the contract doesn’t sell and impossible quantities or prices', function () {
        $other = clientWorld()['contract'];
        $elsewhere = contractProduct();
        app(ContractContext::class)->set($this->w['contract']);

        expect(fn () => ($this->split)([]))->toThrow(OrderRefused::class)
            ->and(fn () => ($this->split)([item($elsewhere, 1)]))->toThrow(OrderRefused::class, 'isn’t part of your contract')
            ->and(fn () => ($this->split)([item($this->w['product'], 0)]))->toThrow(OrderRefused::class)
            ->and(fn () => ($this->split)([item($this->w['product'], 1000)]))->toThrow(OrderRefused::class)
            ->and(fn () => ($this->split)([item($this->w['product'], 1, -1, 0)]))->toThrow(OrderRefused::class)
            ->and(fn () => ($this->split)([item($this->w['product'], 1, 100, 101)]))->toThrow(OrderRefused::class);
    });
});

describe('submitting an order', function () {
    it('reserves the funded lines, stores the totals in cents and moves a card order to awaiting payment', function () {
        $plan = ($this->split)([item($this->w['product'], 3)]);
        $id = submitOrder($this->person, $this->person, $plan);
        $order = orderOf($id);

        expect($order->state->value)->toBe('awaiting_payment')
            ->and([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([2200, 1100, 300])
            ->and([$order->buyer_membership_id, $order->wearer_membership_id])->toBe([$this->person->id, $this->person->id])
            ->and($order->approval_mode->value)->toBe('su')
            ->and($order->submitted_at)->not->toBeNull()
            ->and(AllowanceEntry::query()->where('type', 'reserve')->count())->toBe(2)
            ->and(figures($this->person, $this->w['tops']))->toBe([0, 2, 0]);
    });

    it('goes straight to approval when nothing is paid by card, and to approved when no approval is needed', function () {
        $id = submitOrder($this->person, $this->person, ($this->split)([item($this->w['product'], 1)]));
        expect(stateOf($id))->toBe('awaiting_approval');

        publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'none']));
        $second = submitOrder($this->person, $this->person, ($this->split)([item($this->w['product'], 1)]));
        expect(stateOf($second))->toBe('approved')
            ->and(DB::table('order_approvals')->where('order_id', $second)->count())->toBe(0);
    });

    it('ignores what the browser says: the lines are re-checked and a forged line refuses the whole order', function () {
        $forged = [
            'a card line claiming an allowance' => plannedLine($this->w['product'], 1, Payer::Employee, $this->w['tops']->id),
        ];

        // The database refuses these lines (13A's CHECKs), so a forged line can't even be saved.
        foreach ($forged as $name => $line) {
            $before = orderData();
            expect(dbRefuses(fn () => placeOrder($this->person, $this->person, [$line])))->toBeTrue($name)
                ->and(orderData())->toBe($before);
        }

        // A line whose total is not its price times its quantity can't even be saved (13A's CHECK).
        $id = placeOrder($this->person, $this->person, [plannedLine($this->w['product'], 2)]);
        $before = orderData();

        expect(dbRefuses(fn () => DB::table('lunar_order_lines')->where('order_id', $id)->update(['total' => 1])))->toBeTrue()
            ->and(orderData())->toBe($before);
    });

    it('refuses forged employer lines: no allowance group without employer-pays-all, a wrong group, a product the contract doesn’t sell', function () {
        $other = clientWorld()['contract'];
        $elsewhere = contractProduct();
        app(ContractContext::class)->set($this->w['contract']);
        $groupless = contractProduct();
        $forgeries = [
            'employer line with no group' => plannedLine($groupless, 1),
            'employer line for a grouped product, no group named' => plannedLine($this->w['product'], 1),
            'a group that isn’t the product’s' => plannedLine($groupless, 1, Payer::Employer, $this->w['tops']->id),
            'a product another contract sells' => plannedLine($elsewhere, 1, Payer::Employee),
        ];

        foreach ($forgeries as $name => $line) {
            if ($name === 'a product another contract sells') {
                // The database refuses the line itself: a line can only name a product its own contract sells.
                expect(dbRefuses(fn () => placeOrder($this->person, $this->person, [$line])))->toBeTrue();

                continue;
            }

            $id = placeOrder($this->person, $this->person, [$line]);
            $before = orderData();

            expect(fn () => app(OrderSubmission::class)->submit($id, $this->person))->toThrow(OrderRefused::class, '', $name)
                ->and(orderData())->toBe($before);
        }

        // With employer-pays-all, a group-less employer line is the contract's own rule.
        publishContractVersion(orderRuleParts(['payer_model' => 'employer', 'card_extras_allowed' => false]));
        $id = placeOrder($this->person, $this->person, [plannedLine($groupless, 1)]);
        app(OrderSubmission::class)->submit($id, $this->person);
        expect(orderOf($id)->employer_total_cents)->toBe(1100);
    });

    it('refuses card lines on a contract that doesn’t allow them, even if the lines were saved', function () {
        publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => false]), legacy: true);
        $id = placeOrder($this->person, $this->person, [plannedLine($this->w['product'], 1, Payer::Employee)]);

        expect(fn () => app(OrderSubmission::class)->submit($id, $this->person))->toThrow(OrderRefused::class, 'doesn’t allow paying by card');
    });

    it('changes nothing when the allowance runs out between planning and submitting', function () {
        $plan = ($this->split)([item($this->w['product'], 2)]);
        $id = placeOrder($this->person, $this->person, $plan);
        app(Allowances::class)->reserve($this->person, $this->w['tops']->id, 2, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->w['product'], 2));
        actAs($this->person);
        $before = orderData();

        expect(fn () => app(OrderSubmission::class)->submit($id, $this->person))->toThrow(AllowanceRefused::class)
            ->and(orderData())->toBe($before)
            ->and(stateOf($id))->toBe('draft');
    });

    it('can’t be submitted twice, or by someone other than the signed-in buyer', function () {
        $id = submitOrder($this->person, $this->person, ($this->split)([item($this->w['product'], 1)]));
        expect(fn () => app(OrderSubmission::class)->submit($id, $this->person))->toThrow(OrderRefused::class, 'already been submitted');

        $draft = placeOrder($this->person, $this->person, [plannedLine($this->w['product'], 1)]);
        auth('web')->logout();
        expect(fn () => app(OrderSubmission::class)->submit($draft, $this->person))->toThrow(AuthorizationException::class);
        actAs($this->w['westUser']);
        expect(fn () => app(OrderSubmission::class)->submit($draft, $this->person))->toThrow(AuthorizationException::class);
    });

    it('stores the buyer and the wearer separately when someone orders for another person', function () {
        $buyer = approverIn($this->w['east'], 50);
        $buyer->role->forceFill(['permissions' => [...$buyer->role->permissions, ClientPermissions::ORDER_FOR_OTHERS]])->save();
        app(Allowances::class)->start($this->person);
        $id = submitOrder($buyer, $this->person, ($this->split)([item($this->w['product'], 1)]));
        $order = orderOf($id);

        expect([$order->buyer_membership_id, $order->wearer_membership_id])->toBe([$buyer->id, $this->person->id]);

        // Without the permission, or for someone they can't see, it is refused.
        $nobody = approverIn($this->w['east'], 50);
        $draft = placeOrder($nobody, $this->person, [plannedLine($this->w['product'], 1)]);
        expect(fn () => app(OrderSubmission::class)->submit($draft, $this->person))->toThrow(AuthorizationException::class);
        $draft = placeOrder($buyer, $this->w['westUser'], [plannedLine($this->w['product'], 1)]);
        expect(fn () => app(OrderSubmission::class)->submit($draft, $this->w['westUser']))->toThrow(AuthorizationException::class);
    });
});
