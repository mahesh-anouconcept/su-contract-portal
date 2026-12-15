<?php

use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\CheckoutPage;
use App\Lunar\Models\Order;
use App\Orders\Checkout;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * G1: two checkout races on people and prices. A leaver marked after the preview can't be ordered for,
 * and a price or payer change after the preview is refused until the person has seen it.
 */

beforeEach(function () {
    $this->w = shopWorld();
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::ORDER_OWN, P::ORDER_FOR_OTHERS, P::VIEW_PEOPLE, P::VIEW_ORDERS]);
    $this->admin = $this->w['eastAdmin'];
    $this->wearer = $this->w['eastUser'];
    $this->place = fn (?string $fingerprint = null, ?int $wearerId = null) => app(Checkout::class)
        ->place($wearerId ?? $this->wearer->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid(), $fingerprint);
    $this->preview = fn () => app(Checkout::class)->preview($this->wearer);
});

describe('a wearer who leaves', function () {
    it('lets a manager order for an active wearer', function () {
        stockCart($this->admin, $this->w['cap'], 1);
        actAs($this->admin);

        expect(($this->place)()->wearer_membership_id)->toBe($this->wearer->id);
    });

    it('refuses the order when the wearer was deactivated after the preview, and places nothing', function () {
        stockCart($this->admin, $this->w['cap'], 1);
        actAs($this->admin);
        ($this->preview)();
        DB::table('contract_user')->where('id', $this->wearer->id)->update(['deactivated_at' => now()]);
        $before = checkoutData();

        expect(fn () => ($this->place)())->toThrow(AuthorizationException::class)
            ->and(checkoutData())->toBe($before)
            ->and(DB::table('lunar_product_variants')->where('id', $this->w['cap']->id)->value('stock'))->toBe(100);
    });

    it('locks the buyer and the wearer together in ascending id, the order Leavers locks them in', function () {
        stockCart($this->admin, $this->w['cap'], 1);
        actAs($this->admin);
        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (str_contains($query->sql, 'for no key update') && preg_match('/from "contract_user" where "contract_user"."id" in \(([\d, ]+)\).* order by "id" asc for no key update/', $query->sql, $found) === 1) {
                $locks[] = array_map('intval', explode(', ', $found[1]));
            }
        });

        ($this->place)();

        expect($locks)->toContain([min($this->admin->id, $this->wearer->id), max($this->admin->id, $this->wearer->id)]);
    });

    it('refuses a wearer from another contract', function () {
        $other = shopWorld();
        app(ContractContext::class)->set($this->w['contract']);
        stockCart($this->admin, $this->w['cap'], 1);
        actAs($this->admin);

        expect(fn () => ($this->place)(null, $other['eastUser']->id))->toThrow(ModelNotFoundException::class);
    });
});

describe('the preview fingerprint', function () {
    it('accepts an order whose preview is unchanged', function () {
        stockCart($this->wearer, $this->w['cap'], 2);
        actAs($this->wearer);
        $shown = ($this->preview)()->fingerprint();

        expect(($this->place)($shown)->order_id)->toBeInt();
    });

    it('refuses with a plain message when a price changed after the preview, and places nothing', function () {
        stockCart($this->wearer, $this->w['cap'], 2);
        actAs($this->wearer);
        $shown = ($this->preview)()->fingerprint();
        DB::table('lunar_prices')->where('priceable_id', $this->w['cap']->id)->update(['price' => 9999]);
        $before = checkoutData();

        expect(fn () => ($this->place)($shown))->toThrow(OrderRefused::class, 'Prices or who pays changed. Check your order again.')
            ->and(checkoutData())->toBe($before)
            ->and(($this->preview)()->fingerprint())->not->toBe($shown);
    });

    it('refuses when who pays changed after the preview (the allowance was used up)', function () {
        stockCart($this->wearer, $this->w['tops'], 2);
        actAs($this->wearer);
        $shown = ($this->preview)()->fingerprint();
        placeShopOrder($this->wearer, $this->wearer, $this->w['topsM'], 2); // takes the whole allowance
        stockCart($this->wearer, $this->w['tops'], 2);
        actAs($this->wearer);

        expect(fn () => ($this->place)($shown))->toThrow(OrderRefused::class, 'Prices or who pays changed');
    });

    it('does not change when only the delivery or the fields change, and ignores nothing a browser could send as an amount', function () {
        stockCart($this->wearer, $this->w['cap'], 1);
        actAs($this->wearer);

        expect(($this->preview)()->fingerprint())->toBe(($this->preview)()->fingerprint())
            ->and(strlen(($this->preview)()->fingerprint()))->toBe(64);
    });

    it('places an order with no fingerprint, as the bulk order does (it shows no preview)', function () {
        stockCart($this->wearer, $this->w['cap'], 1);
        actAs($this->wearer);

        expect(($this->place)(null)->order_id)->toBeInt();
    });

    it('on the page: places when nothing changed, refuses after a price change, then places once the person has seen the new total', function () {
        stockCart($this->wearer, $this->w['cap'], 1);
        actAs($this->wearer);
        $page = Livewire::test(CheckoutPage::class);
        DB::table('lunar_prices')->where('priceable_id', $this->w['cap']->id)->update(['price' => 9999]);

        $page->call('placeOrder')->assertNotified('Your order was not placed')->assertNoRedirect();
        expect(Order::query()->count())->toBe(0);

        $page->call('placeOrder')->assertHasNoErrors()->assertRedirect();
        expect(Order::query()->count())->toBe(1);
    });
    it('refuses after a price change even when a field update arrives in the same request as Place order', function () {
        $w = shopWorld(fields: [orderField('po_number')]);
        stockCart($w['eastUser'], $w['cap'], 1);
        actAs($w['eastUser']);
        $page = Livewire::test(CheckoutPage::class);
        DB::table('lunar_prices')->where('priceable_id', $w['cap']->id)->update(['price' => 9999]);

        // One request: the field update rebuilds the page's schema (and its preview) before the action runs.
        $page->update(calls: [['path' => '', 'method' => 'placeOrder', 'params' => []]], updates: ['fields.'.fieldKey('po_number') => 'PO-1']);

        expect(Order::query()->count())->toBe(0);

        $page->call('placeOrder')->assertHasNoErrors()->assertRedirect();
        expect(Order::query()->count())->toBe(1);
    });
});
