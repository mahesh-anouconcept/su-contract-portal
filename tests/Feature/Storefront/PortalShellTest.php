<?php

use App\Allowances\Allowances;
use App\Branding\ContractBrand;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\Shop;
use App\Filament\Client\Shell\AllowanceMeter;
use App\Models\AllowanceAccount;
use App\Support\ContractContext;

beforeEach(function () {
    $this->w = shopWorld();
    giveAddress($this->w['west']);
    usePanel('portal');
    app(ContractContext::class)->set($this->w['contract']);
});

describe('the allowance meter', function () {
    it('equals the engine balance before and after an order', function () {
        $person = $this->w['eastUser'];
        $balance = fn (): int => (int) collect(app(Allowances::class)->balances(
            AllowanceAccount::query()->where('membership_id', $person->getKey())->pluck('id')->all()
        ))->sum(fn ($b): int => $b->available);

        expect(app(AllowanceMeter::class)->for($person)['left'])->toBe($balance())->toBe(2);

        placeShopOrder($person, $person, $this->w['tops'], 1);
        app(ContractContext::class)->set($this->w['contract']);

        expect(app(AllowanceMeter::class)->for($person)['left'])->toBe($balance())->toBe(1);
    });

    it('shows on the shop page and is null for someone without an account', function () {
        actAs($this->w['eastUser']);
        $this->get(Shop::getUrl())->assertOk()->assertSee('Your allowance');

        expect(app(AllowanceMeter::class)->for(null))->toBeNull();
    });
});

describe('the brand', function () {
    it('writes tokens from the contract colour only', function () {
        $tokens = ContractBrand::for($this->w['contract'])->tokens();

        expect($tokens)->toHaveKeys(['--brand-primary', '--brand-on-primary', '--brand-subtle', '--brand-subtle-fg']);
        foreach ($tokens as $value) {
            expect($value)->toMatch('/^#[0-9a-f]{6}$/');
        }
    });
});

describe('who can see what', function () {
    it('never shows another person’s orders on my orders, in the pills or the page', function () {
        $mine = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 1);
        $peer = placeShopOrder($this->w['westUser'], $this->w['westUser'], $this->w['cap'], 1);
        app(ContractContext::class)->set($this->w['contract']);

        actAs($this->w['eastUser']);
        $this->get(MyOrders::getUrl())->assertOk()->assertSee('All · 1')->assertDontSee('#'.$peer->order_id.'<');
        $this->get(OrderConfirmationPage::getUrl(['orderId' => $peer->order_id]))->assertNotFound();
        $this->get(OrderConfirmationPage::getUrl(['orderId' => $mine->order_id]))->assertOk();
    });

    it('refuses another contract’s order and product by ID on every client page', function () {
        $theirs = shopWorld();
        $theirOrder = placeShopOrder($theirs['eastUser'], $theirs['eastUser'], $theirs['tops'], 1);
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastUser']);

        $this->get(OrderConfirmationPage::getUrl(['orderId' => $theirOrder->order_id]))->assertNotFound();
        $this->get(ProductPage::getUrl(['productId' => $theirs['topsProduct']]))->assertNotFound();
        $this->get(MyOrders::getUrl())->assertOk()->assertSee('All · 0');
    });

    it('sends a signed-out visitor away from the client pages', function () {
        foreach ([MyOrders::getUrl(), ProductPage::getUrl(['productId' => $this->w['topsProduct']])] as $url) {
            $this->get($url)->assertRedirect();
        }
    });
});
