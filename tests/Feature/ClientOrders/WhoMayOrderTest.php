<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\Enums\WhoOrders;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\BulkOrders;
use App\Orders\Checkout;
use App\Orders\OrderRefused;
use App\Orders\OrderRules;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/*
 * Decision 1 (B4a): the who_can_order block is the one rule for who may order. It is checked
 * first, then the access ceiling and role. Each setting is tested in both directions.
 */

function whoWorld(string $who): array
{
    $w = shopWorld(whoOrders: $who);
    grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]);
    giveAddress($w['east'], subAgent: true);

    return $w;
}

/** Tries a real checkout of one top as $buyer for $wearer, returns null or the refusal. */
function tryCheckout($w, $buyer, $wearer): ?Throwable
{
    try {
        placeShopOrder($buyer, $wearer, $w['tops']);

        return null;
    } catch (OrderRefused|AuthorizationException|CartRefused $refused) {
        return $refused;
    }
}

describe('who_orders = people', function () {
    beforeEach(fn () => $this->w = whoWorld('people'));

    it('lets people order for themselves', function () {
        expect(tryCheckout($this->w, $this->w['eastUser'], $this->w['eastUser']))->toBeNull()
            ->and(OrderDetail::query()->count())->toBe(1);
    });

    it('refuses an admin who orders for someone else, though the role allows it', function () {
        $refused = tryCheckout($this->w, $this->w['eastAdmin'], $this->w['eastUser']);

        expect($refused)->toBeInstanceOf(OrderRefused::class)->and($refused->getMessage())->toContain('for themselves')
            ->and(OrderDetail::query()->count())->toBe(0);
    });

    it('refuses bulk orders and adding recipients', function () {
        actAs($this->w['eastAdmin']);

        expect(fn () => app(BulkOrders::class)->place([['wearer_id' => $this->w['eastUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 1]]]], [], (string) Str::uuid()))
            ->toThrow(OrderRefused::class)
            ->and(fn () => app(Recipients::class)->add('Pat', $this->w['east']->id, $this->w['eastAdmin']))->toThrow(ClientAccessRefused::class);
    });
});

describe('who_orders = others', function () {
    beforeEach(fn () => $this->w = whoWorld('others'));

    it('refuses a person who orders for themselves', function () {
        $refused = tryCheckout($this->w, $this->w['eastAdmin'], $this->w['eastAdmin']);

        expect($refused)->toBeInstanceOf(OrderRefused::class)->and($refused->getMessage())->toContain('other people')
            ->and(OrderDetail::query()->count())->toBe(0);
    });

    it('lets an admin order for someone they can see, and refuses sideways', function () {
        expect(tryCheckout($this->w, $this->w['eastAdmin'], $this->w['eastUser']))->toBeNull()
            ->and(tryCheckout($this->w, $this->w['eastAdmin'], $this->w['westUser']))->toBeInstanceOf(Throwable::class)
            ->and(OrderDetail::query()->count())->toBe(1);
    });

    it('gives the cart only to people who have a way to order', function () {
        // eastUser may order for themselves by role but not for others, so this contract gives them nothing to do.
        actAs($this->w['eastUser']);
        expect(fn () => app(ContractCart::class)->add($this->w['tops']->id, 1))->toThrow(AuthorizationException::class);

        actAs($this->w['eastAdmin']);
        expect(app(ContractCart::class)->add($this->w['tops']->id, 1)->lines)->toHaveCount(1);
    });

    it('allows bulk orders and recipients', function () {
        actAs($this->w['eastAdmin']);
        $results = app(BulkOrders::class)->place([['wearer_id' => $this->w['eastUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 1]]]], [], (string) Str::uuid());

        expect($results[0]['ok'])->toBeTrue()
            ->and(app(Recipients::class)->add('Pat', $this->w['east']->id, $this->w['eastAdmin']))->toBeInstanceOf(Membership::class);
    });
});

describe('who_orders = both', function () {
    beforeEach(fn () => $this->w = whoWorld('both'));

    it('allows both kinds of order, and the role still decides who', function () {
        expect(tryCheckout($this->w, $this->w['eastUser'], $this->w['eastUser']))->toBeNull()
            ->and(tryCheckout($this->w, $this->w['eastAdmin'], $this->w['eastUser']))->toBeNull()
            ->and(tryCheckout($this->w, $this->w['eastUser'], $this->w['eastAdmin']))->toBeInstanceOf(AuthorizationException::class);
    });
});

describe('a missing or unknown value', function () {
    $version = fn (array $blocks): ContractVersion => (new ContractVersion)->forceFill(['snapshot' => ['parts' => ['ordering' => $blocks]]]);

    it('is refused, never guessed', function () use ($version) {
        $none = $version([]);
        $unknown = $version([['type' => 'who_can_order', 'data' => ['who_orders' => 'none']]]);
        $number = $version([['type' => 'who_can_order', 'data' => ['who_orders' => 1]]]);
        $good = $version([['type' => 'who_can_order', 'data' => ['who_orders' => 'others']]]);

        foreach ([$none, $unknown, $number] as $damaged) {
            expect(fn () => OrderRules::whoOrders($damaged))->toThrow(ContractRulesRefused::class);
        }

        expect(OrderRules::whoOrders($good))->toBe(WhoOrders::Others);
    });

    it('gives no cart when the contract has no live version', function () {
        $w = shopWorld(publish: false);
        actAs($w['eastUser']);

        expect(Gate::forUser(auth('web')->user())->allows('use', Cart::class))->toBeFalse();
    });
});

it('never lets one contract’s block decide for another contract', function () {
    $w = whoWorld('people');
    $other = whoWorld('others');
    // $other made its contract current; its rule is "others", mine is "people".
    expect(OrderRules::whoOrders(app(ContractVersions::class)->live()))->toBe(WhoOrders::Others);
    app(ContractContext::class)->set($w['contract']);
    expect(OrderRules::whoOrders(app(ContractVersions::class)->live()))->toBe(WhoOrders::People);
});
