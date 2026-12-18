<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Enums\WhoOrders;
use App\Filament\Client\Pages\BulkOrder;
use App\Filament\Client\Pages\CheckoutPage;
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
use App\Orders\OrderSubmission;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Decision 1 (B4a): the who_can_order block is the one rule for who may order. It is checked
 * first, then the access ceiling and role. Each setting is tested in both directions.
 */

function whoWorld(string $who): array
{
    $w = shopWorld(['payer_model' => 'employer', 'card_extras_allowed' => false], whoOrders: $who); // the company pays everything, so any who-orders answer is a current choice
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
        publishFrozenWhoOrders('people');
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
            ->and(tryCheckout($this->w, $this->w['eastAdmin'], $this->w['westUser']))->toBeInstanceOf(AuthorizationException::class)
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

/** An admin whose role holds only "Order for other people" (and the order list), not "order for themselves". */
function onlyOrdersForOthers(array $w): void
{
    $w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]])->save();
}

describe('an admin who only holds “order for others” cannot order for themselves', function () {
    it('is refused under others and under both, by the rule that applies', function (string $who, string $refusal) {
        $w = whoWorld($who);
        onlyOrdersForOthers($w);

        // Under "others" the contract's block refuses; under "both" the block allows it and the role refuses.
        expect(tryCheckout($w, $w['eastAdmin'], $w['eastAdmin']))->toBeInstanceOf($refusal)
            ->and(OrderDetail::query()->count())->toBe(0);
    })->with([
        'others' => ['others', OrderRefused::class],
        'both' => ['both', AuthorizationException::class],
    ]);
});

describe('the cart follows the block and the matching permission', function () {
    $bulk = fn ($w) => app(BulkOrders::class)->place([['wearer_id' => $w['eastUser']->id, 'items' => [['variant_id' => $w['tops']->id, 'quantity' => 1]]]], [], (string) Str::uuid());

    it('gives an admin with only “order for others” the cart and bulk orders under others', function () use ($bulk) {
        $w = whoWorld('others');
        onlyOrdersForOthers($w);
        actAs($w['eastAdmin']);

        expect(app(ContractCart::class)->add($w['tops']->id, 1)->lines)->toHaveCount(1);
        app(ContractCart::class)->remove(app(ContractCart::class)->view()->lines->first()->id);
        expect($bulk($w)[0]['ok'])->toBeTrue();
    });

    it('gives that same admin the cart and bulk orders under both', function () use ($bulk) {
        $w = whoWorld('both');
        onlyOrdersForOthers($w);
        actAs($w['eastAdmin']);

        expect(app(ContractCart::class)->add($w['tops']->id, 1)->lines)->toHaveCount(1);
        app(ContractCart::class)->remove(app(ContractCart::class)->view()->lines->first()->id);
        expect($bulk($w)[0]['ok'])->toBeTrue();
    });

    it('refuses that admin the cart under people, where only ordering for oneself counts', function () {
        $w = whoWorld('people');
        onlyOrdersForOthers($w);
        actAs($w['eastAdmin']);

        expect(fn () => app(ContractCart::class)->add($w['tops']->id, 1))->toThrow(AuthorizationException::class);
    });

    it('refuses a person with only “order for themselves” the cart under others, and keeps it for them under people and both', function () {
        $w = whoWorld('others');
        actAs($w['eastUser']);
        expect(fn () => app(ContractCart::class)->add($w['tops']->id, 1))->toThrow(AuthorizationException::class);

        foreach (['people', 'both'] as $who) {
            publishWhoOrders($who);
            actAs($w['eastUser']);
            expect(app(ContractCart::class)->add($w['tops']->id, 1)->lines)->not->toBeEmpty();
        }
    });

    it('refuses a person with neither permission, whatever the block says', function () {
        foreach (['people', 'others', 'both'] as $who) {
            $w = whoWorld($who);
            $w['branchAdminRole']->forceFill(['permissions' => [P::VIEW_ORDERS]])->save();
            actAs($w['eastAdmin']);

            expect(fn () => app(ContractCart::class)->add($w['tops']->id, 1))->toThrow(AuthorizationException::class);
        }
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

/** Publishes a new live version of the contract that only changes who may order. */
function publishWhoOrders(string $who): void
{
    publishContractVersion([...orderRuleParts(whoOrders: $who), 'delivery' => contractParts(['branch'])['delivery']], legacy: true);
}

/**
 * Publishes, straight to the versions table, a version whose ceiling still allows ordering for other people under any rule. Versions
 * frozen before "who orders for whom" was asked only in Who can order look like this (piece 2), so the order rules must refuse on their own.
 */
function publishFrozenWhoOrders(string $who): void
{
    publishSnapshotDirect([...orderRuleParts(whoOrders: $who), 'delivery' => contractParts(['branch'])['delivery']]);
}

describe('each step refuses on its own, against the live rule at the time', function () {
    beforeEach(fn () => $this->w = whoWorld('both'));

    it('refuses the checkout preview after the rule changes under a full cart', function () {
        // The admin may still use the cart under "people" (they may order for themselves), so only the checkout rule can refuse.
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        publishFrozenWhoOrders('people');

        expect(fn () => app(Checkout::class)->preview($this->w['eastUser']))->toThrow(OrderRefused::class, 'for themselves');

        // Published today, "people" leaves ordering for others out of the ceiling, so the permission check refuses first.
        publishWhoOrders('people');
        expect(fn () => app(Checkout::class)->preview($this->w['eastUser']))->toThrow(AuthorizationException::class);
    });

    it('refuses to place the order after the rule changes under a full cart, and writes nothing', function () {
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        publishWhoOrders('people');
        $before = checkoutData();
        $inserts = [];
        DB::listen(function ($query) use (&$inserts): void {
            if (str_starts_with($query->sql, 'insert into "lunar_orders"')) {
                $inserts[] = $query->sql;
            }
        });

        // Submission would refuse too, but only after the order was written: checkout must refuse before that.
        expect(fn () => app(Checkout::class)->place($this->w['eastUser']->id, 'branch:'.$this->w['eastUser']->account_id, [], (string) Str::uuid()))
            ->toThrow(OrderRefused::class, 'for themselves')
            ->and($inserts)->toBe([])
            ->and(checkoutData())->toBe($before);
    });

    it('lets submission judge by the order’s own pinned version, not the live one', function () {
        $line = fn () => [plannedLine($this->w['tops']->product_id, 1, Payer::Employee)];

        publishWhoOrders('others');
        $pinnedOthers = placeOrder($this->w['eastAdmin'], $this->w['eastAdmin'], $line());
        publishWhoOrders('both');
        $pinnedBoth = placeOrder($this->w['eastUser'], $this->w['eastUser'], $line());

        // Pinned to "others": an own order is refused although the live rule now says "both".
        actAs($this->w['eastAdmin']);
        expect(fn () => app(OrderSubmission::class)->submit($pinnedOthers, $this->w['eastAdmin']))->toThrow(OrderRefused::class, 'other people');

        // Pinned to "both": an own order goes through although the live rule now says "others".
        publishWhoOrders('others');
        actAs($this->w['eastUser']);
        expect(app(OrderSubmission::class)->submit($pinnedBoth, $this->w['eastUser'])->state)->not->toBe(OrderState::Draft);
    });
});

describe('the screens offer only what the block allows', function () {
    beforeEach(fn () => usePanel('portal'));

    it('offers only “Me” under people, however the role reads', function () {
        $w = whoWorld('people');
        stockCart($w['eastAdmin'], $w['tops'], 1);

        Livewire::test(CheckoutPage::class)->assertSet('wearerId', $w['eastAdmin']->id)->assertDontSee('Who is this order for?');
    });

    it('offers only other people under others, and starts on the first of them, not on “Me”', function () {
        $w = whoWorld('others');
        stockCart($w['eastAdmin'], $w['tops'], 1);

        Livewire::test(CheckoutPage::class)->assertSet('wearerId', $w['eastUser']->id)->assertDontSee('Me (');
    });

    it('offers no “Me” to an admin who only holds “order for others” under both, and starts on a person', function () {
        $w = whoWorld('both');
        onlyOrdersForOthers($w);
        stockCart($w['eastAdmin'], $w['tops'], 1);

        Livewire::test(CheckoutPage::class)->assertSet('wearerId', $w['eastUser']->id)->assertDontSee('Me (');
    });

    it('offers “Me” first and other people too under both', function () {
        $w = whoWorld('both');
        stockCart($w['eastAdmin'], $w['tops'], 1);

        Livewire::test(CheckoutPage::class)->assertSet('wearerId', $w['eastAdmin']->id)->assertSee('Who is this order for?')->assertSee('Me (')->assertSee($w['eastUser']->user->name);
    });

    it('renders the checkout page safely for a person who has no ordering choice, and places nothing', function () {
        // Under "others", a person who may only order for themselves has no choice to offer. The page shows a refusal, not a picker or an error page.
        $w = whoWorld('others');
        actAs($w['eastUser']);

        $page = Livewire::test(CheckoutPage::class)
            ->assertOk()
            ->assertSet('wearerId', $w['eastUser']->id)
            ->assertDontSee('Who is this order for?')
            ->assertDontSee('Me (')
            ->assertSee('This action is unauthorized.'); // the cart refuses them, so the page shows the refusal and no review

        $before = checkoutData();
        $page->call('placeOrder')->assertNotified('Your order was not placed');

        expect(checkoutData())->toBe($before)->and(OrderDetail::query()->count())->toBe(0);
    });

    it('offers nobody in a bulk order under people, and the people below under others and both', function () {
        $item = fn ($w) => [['wearer_id' => $w['eastUser']->id, 'items' => [['variant_id' => $w['tops']->id, 'quantity' => 1]]]];
        $w = whoWorld('people');
        actAs($w['eastAdmin']);
        Livewire::test(BulkOrder::class)->assertForbidden(); // published today, "people" leaves ordering for others out of the ceiling
        publishFrozenWhoOrders('people');
        actAs($w['eastAdmin']);
        Livewire::test(BulkOrder::class)->fillForm(['rows' => $item($w)])->call('place')->assertHasFormErrors();

        foreach (['others', 'both'] as $who) {
            publishWhoOrders($who);
            actAs($w['eastAdmin']);
            Livewire::test(BulkOrder::class)->fillForm(['rows' => $item($w)])->call('place')->assertHasNoFormErrors();
        }
    });
});
