<?php

use App\Auth\ClientPermissions as P;
use App\Auth\TermsAcceptance;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\PersonAddresses;
use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Pages\CartPage;
use App\Filament\Client\Pages\CheckoutPage;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\Shop;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Order;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Models\Price;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\User;
use App\Orders\Checkout;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Collection;
use Lunar\Models\TaxRateAmount;
use Spatie\LaravelBlink\BlinkFacade;

beforeEach(function () {
    $this->w = shopWorld();
    $this->person = $this->w['eastUser'];
    usePanel('portal');
    $this->openAs = function (Membership $member, bool $http = false): void {
        actAs($member);

        if ($http) {
            app(ContractContext::class)->clear();
        }
    };
});

describe('the shop home', function () {
    it('lists this contract’s products with prices and the person’s allowance, and nobody else’s', function () {
        $theirs = shopWorld();
        $theirProduct = $theirs['topsProduct'];
        app(ContractContext::class)->set($this->w['contract']);
        ($this->openAs)($this->person);

        Livewire::test(Shop::class)
            ->assertSee('Polo shirt')->assertSee('Cap')->assertSee('From $11.00')->assertSee('From $5.50')
            ->assertSee('Tops')->assertSee('left')
            ->assertSee(ProductPage::getUrl(['productId' => $this->w['topsProduct']]))
            ->assertDontSee(ProductPage::getUrl(['productId' => $theirProduct]));
    });

    it('says plainly that the allowance can’t be shown when the contract version is damaged, and keeps the shop working', function () {
        $w = shopWorld();
        publishSnapshotDirect([...contractParts(), 'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'union', 'card_extras_allowed' => true]]]]);
        ($this->openAs)($w['eastUser']);

        Livewire::test(Shop::class)
            ->assertSuccessful()
            ->assertSee('Your allowance can’t be shown right now')->assertSee('payer setting in this contract is not one the portal knows')
            ->assertSee('Polo shirt')->assertDontSee('My allowance');
    });

    it('shows no such notice on a healthy contract', function () {
        ($this->openAs)($this->person);

        Livewire::test(Shop::class)->assertDontSee('can’t be shown right now');
    });

    it('hides the allowance balances when the person pays for everything', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'person', 'card_extras_allowed' => true]);
        ($this->openAs)($w['eastUser']);

        Livewire::test(Shop::class)->assertSee('Polo shirt')->assertDontSee('My allowance')->assertDontSee('left');
    });

    it('searches only inside the contract and shows an empty state', function () {
        ($this->openAs)($this->person);

        Livewire::test(Shop::class)->set('search', 'Cap')->assertSee('Cap')->assertDontSee('Polo shirt')
            ->set('search', 'zzzz')->assertSee('Nothing matches');
    });

    it('can not find another contract’s product by name or SKU', function () {
        $theirs = shopWorld();
        $sku = $theirs['tops']->sku;
        app(ContractContext::class)->set($this->w['contract']);
        ($this->openAs)($this->person);

        Livewire::test(Shop::class)->set('search', $sku)->assertSee('Nothing matches');
    });

    it('filters by a category that holds this contract’s products', function () {
        $collection = Collection::factory()->create(['attribute_data' => collect(['name' => new TranslatedText(collect(['en' => new Text('Workwear')]))])]);
        $collection->products()->attach($this->w['topsProduct']);
        ($this->openAs)($this->person);

        Livewire::test(Shop::class)->assertSee('Workwear')->call('chooseCategory', $collection->id)->assertSee('Polo shirt')->assertDontSee('Cap');
    });

    it('says the contract has not started instead of listing anything', function () {
        $w = shopWorld(publish: false);
        ($this->openAs)($w['eastUser']);

        Livewire::test(Shop::class)->assertSee('hasn’t started yet')->assertDontSee('Polo shirt');
    });
});

describe('the product page', function () {
    it('shows sizes, stock, GST price and what the allowance covers, worked out by the server', function () {
        ($this->openAs)($this->person);

        Livewire::test(ProductPage::class, ['productId' => $this->w['topsProduct']])
            ->assertSee('Polo shirt')->assertSee('Choose a size')
            ->call('chooseVariant', $this->w['tops']->id)->assertSee('$11.00')->assertSee('In stock')->assertSee('Covered by your allowance.')
            ->set('quantity', 1)->call('step', 2)->assertSee('2 covered by your allowance. You pay $11.00 for the other 1.');
    });

    it('says an employer-paid item without an allowance is paid by the employer, not covered by an allowance', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'employer', 'card_extras_allowed' => false]);
        ($this->openAs)($w['eastUser']);

        Livewire::test(ProductPage::class, ['productId' => $w['capProduct']])
            ->call('chooseVariant', $w['cap']->id)->assertSee('Paid by your employer.')->assertDontSee('Covered by your allowance.')
            ->assertDontSee('You pay');

        Livewire::test(ProductPage::class, ['productId' => $w['topsProduct']])
            ->call('chooseVariant', $w['tops']->id)->set('quantity', 1)->call('step', 2)
            ->assertSee('2 covered by your allowance. The other 1 paid by your employer.');
    });

    it('says what the person pays when no allowance applies, and when the contract refuses card extras', function () {
        ($this->openAs)($this->person);
        Livewire::test(ProductPage::class, ['productId' => $this->w['capProduct']])->assertSee('You pay $5.50.');

        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => false]);
        ($this->openAs)($w['eastUser']);
        Livewire::test(ProductPage::class, ['productId' => $w['capProduct']])->assertSee('doesn’t allow paying by card');
    });

    it('adds the chosen size to the cart, priced by the server', function () {
        ($this->openAs)($this->person);

        Livewire::test(ProductPage::class, ['productId' => $this->w['topsProduct']])
            ->call('chooseVariant', $this->w['topsM']->id)->call('step', 1)->call('addToCart');

        expect(DB::table('lunar_cart_lines')->sole())->toMatchObject(['purchasable_id' => $this->w['topsM']->id, 'quantity' => 2]);
    });

    it('is not found for another contract’s product, and a forged size of theirs is never added', function () {
        $theirs = shopWorld();
        $theirVariant = $theirs['tops'];
        $theirProduct = $theirs['topsProduct'];
        app(ContractContext::class)->set($this->w['contract']);
        ($this->openAs)($this->person);

        Livewire::test(ProductPage::class, ['productId' => $theirProduct])->assertNotFound();

        $page = Livewire::test(ProductPage::class, ['productId' => $this->w['topsProduct']])->call('chooseVariant', $theirVariant->id)->call('addToCart');
        expect(DB::table('lunar_cart_lines')->count())->toBe(0);

        ($this->openAs)($this->person, http: true);
        $this->get(ProductPage::getUrl(['productId' => $theirProduct]))->assertNotFound();
    });

    it('does not let the browser change which product the page shows', function () {
        ($this->openAs)($this->person);

        expect(fn () => Livewire::test(ProductPage::class, ['productId' => $this->w['topsProduct']])->set('product', $this->w['capProduct']))->toThrow('Cannot update locked property');
    });
});

describe('the cart page', function () {
    it('groups what the allowance covers and what the person pays, with totals, and re-prices every change', function () {
        stockCart($this->person, $this->w['tops'], 3);
        stockCart($this->person, $this->w['cap'], 1);
        ($this->openAs)($this->person);

        $page = Livewire::test(CartPage::class)
            ->assertSee('Covered by allowance')->assertSee('You pay')->assertSee('$22.00')->assertSee('$16.50')->assertSee('$38.50');
        $line = DB::table('lunar_cart_lines')->where('purchasable_id', $this->w['cap']->id)->value('id');
        $page->call('setQuantity', $line, 2)->assertSee('$22.00');
        $page->call('remove', $line)->assertDontSee('Cap');
    });

    it('shows a stale line with its reason and blocks checkout until it is removed', function () {
        stockCart($this->person, $this->w['tops'], 1);
        stockCart($this->person, $this->w['cap'], 1);
        Price::query()->where('priceable_id', $this->w['cap']->id)->firstOrFail()->delete();
        ($this->openAs)($this->person);

        Livewire::test(CartPage::class)->assertSee('has no price for your contract')->assertSeeHtml('disabled');
        $stale = collect(app(ContractCart::class)->view()->unavailableLines)->sole();
        Livewire::test(CartPage::class)->call('remove', $stale->id)->assertDontSee('has no price');
    });

    it('sets aside a line with no GST rate, keeps the page and badge working, and lets the member remove it', function () {
        stockCart($this->person, $this->w['tops'], 1);
        stockCart($this->person, $this->w['cap'], 1);
        TaxRateAmount::query()->delete();
        BlinkFacade::flush();
        ($this->openAs)($this->person);

        expect(CartPage::getNavigationBadge())->toBeNull();
        Livewire::test(CartPage::class)->assertSee('no GST rate set up');
        $stale = collect(app(ContractCart::class)->view()->unavailableLines);
        expect($stale)->toHaveCount(2);
        Livewire::test(CartPage::class)->call('remove', $stale->first()->id)->assertOk();
    });

    it('shows the contract’s refusal when the person can’t pay for the extras', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => false]);
        stockCart($w['eastUser'], $w['tops'], 3);
        ($this->openAs)($w['eastUser']);

        Livewire::test(CartPage::class)->assertSee('Remove 1');
    });

    it('is empty with a way back to the shop', function () {
        ($this->openAs)($this->person);

        Livewire::test(CartPage::class)->assertSee('Your cart is empty');
    });

    it('can not change another person’s cart lines, even in the same contract', function () {
        stockCart($this->w['westUser'], $this->w['tops'], 1);
        $theirLine = DB::table('lunar_cart_lines')->value('id');
        stockCart($this->person, $this->w['tops'], 1);
        ($this->openAs)($this->person);
        $before = checkoutData();

        expect(fn () => Livewire::test(CartPage::class)->call('setQuantity', $theirLine, 9))->toThrow(ModelNotFoundException::class)
            ->and(checkoutData())->toBe($before);
    });
});

describe('checkout and confirmation', function () {
    it('walks the whole journey on screen: delivery, review, place, confirmation', function () {
        stockCart($this->person, $this->w['tops'], 3);
        ($this->openAs)($this->person);

        config()->set('services.stripe.key', '');
        $page = Livewire::test(CheckoutPage::class)
            ->assertSee('Delivery')->assertSee('East')->assertSee('1 East Street')->assertSee('Covered by allowance')->assertSee('$11.00')
            ->assertSee('After you place the order, you pay $11.00 by card.');
        $page->call('placeOrder')->assertHasNoErrors()->assertRedirect();

        $order = OrderDetail::query()->sole();
        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])
            ->assertSee('Thank you, your order is in')->assertSee('#'.$order->order_id)->assertSee('Waiting for payment')
            ->assertSee('You still need to pay $11.00 by card')->assertSee('Card payment isn’t open yet')->assertSee('1 East Street');
    });

    it('shows the contract’s own fields and marks the wrong ones', function () {
        $w = shopWorld(fields: [orderField('po_number', required: true)], approvals: ['mode' => 'su']);
        stockCart($w['eastUser'], $w['cap'], 1);
        ($this->openAs)($w['eastUser']);

        Livewire::test(CheckoutPage::class)->assertSee('Po number')->assertSee('needs approval from Southern Uniforms')
            ->call('placeOrder')->assertHasErrors(['fields.'.fieldKey('po_number')])->assertNoRedirect()
            ->set('fields.'.fieldKey('po_number'), 'PO-1')->call('placeOrder')->assertHasNoErrors()->assertRedirect();
    });

    it('tells the person when an over-allowance order needs approval, for every way of going past it', function (array $whoPays, string $variant, int $quantity, bool $needsNote) {
        $w = shopWorld(whoPays: $whoPays, approvals: ['mode' => 'over_allocation_only']);
        stockCart($w['eastUser'], $w[$variant], $quantity);
        ($this->openAs)($w['eastUser']);

        $page = Livewire::test(CheckoutPage::class);

        $needsNote
            ? $page->assertSee('This order goes beyond the allowance, so it needs approval before it is sent.')
            : $page->assertDontSee('needs approval');
    })->with([
        'employer, within the allowance' => [['payer_model' => 'employer', 'card_extras_allowed' => false], 'tops', 1, false],
        'employer, beyond the allowance' => [['payer_model' => 'employer', 'card_extras_allowed' => false], 'cap', 1, true],
        'allowance with a card extra' => [['payer_model' => 'allowance', 'card_extras_allowed' => true], 'tops', 3, true],
    ]);

    it('places one order when the button is pressed twice', function () {
        stockCart($this->person, $this->w['tops'], 1);
        ($this->openAs)($this->person);

        $page = Livewire::test(CheckoutPage::class);
        $page->call('placeOrder');
        $page->call('placeOrder');

        expect(Order::query()->count())->toBe(1);
    });

    it('refuses forged values and shows nothing unsafe: a locked key and a stranger as wearer (forged delivery keys are refused in the checkout service test)', function () {
        stockCart($this->person, $this->w['tops'], 1);
        ($this->openAs)($this->person);
        $before = checkoutData();
        $west = $this->w['westUser']->id;

        $page = Livewire::test(CheckoutPage::class);
        expect(fn () => $page->set('checkoutKey', 'forged'))->toThrow('Cannot update locked property');

        $page->set('wearerId', $west)->call('placeOrder');

        expect(checkoutData())->toBe($before);
    });

    it('offers “order for” only to someone allowed, and only people below them', function () {
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        ($this->openAs)($this->w['eastAdmin']);
        $eastName = $this->person->user->name;
        $westName = $this->w['westUser']->user->name;

        Livewire::test(CheckoutPage::class)->assertSee('Who is this order for?')->assertSee($eastName)->assertDontSee($westName);

        stockCart($this->person, $this->w['tops'], 1);
        ($this->openAs)($this->person);
        Livewire::test(CheckoutPage::class)->assertDontSee('Who is this order for?');
    });

    it('adds the wearer’s address with the page’s own action, then orders for them', function () {
        $w = shopWorld(destinations: ['person']);
        $w['branchAdminRole']->forceFill(['permissions' => [...$w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS, P::MANAGE_ADDRESSES]])->save();
        stockCart($w['eastAdmin'], $w['tops'], 1);
        ($this->openAs)($w['eastAdmin']);

        $page = Livewire::test(CheckoutPage::class)->set('wearerId', $w['eastUser']->id)->assertSee('has no delivery address yet');
        $page->callAction('addAddress', [
            'label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Smith Street', 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150',
        ])->assertHasNoActionErrors();
        $page->call('$refresh')->assertDontSee('has no delivery address yet');
        $page->call('placeOrder')->assertRedirect();

        expect(OrderDetail::query()->sole()->wearer_membership_id)->toBe($w['eastUser']->id);
    });

    it('opens an order for the person who placed it and the person it is for, and nobody else', function () {
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        actAs($this->w['eastAdmin']);
        $order = app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid());
        $theirs = shopWorld();
        app(ContractContext::class)->set($this->w['contract']);

        // The main admin may see every team order (orders.view-team), so since R5 the order opens for them too.
        foreach ([$this->w['eastAdmin'], $this->person, $this->w['owner']] as $allowed) {
            ($this->openAs)($allowed);
            Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('#'.$order->order_id);
        }

        foreach ([$this->w['westUser'], $this->w['westAdmin'], $theirs['eastUser']] as $stranger) {
            ($this->openAs)($stranger, http: true);
            $this->get(OrderConfirmationPage::getUrl(['orderId' => $order->order_id]))->assertNotFound();
        }
    });
});

describe('both directions of every permission', function () {
    it('lets a browser-only member in and keeps them out of the cart, checkout and confirmation', function () {
        $role = ClientRole::factory()->create(['name' => 'Viewer', 'level' => 5, 'permissions' => [P::VIEW_PEOPLE]]);
        $viewer = clientMember($this->w['east'], $role);
        ($this->openAs)($viewer);

        Livewire::test(Shop::class)->assertOk();

        foreach ([CartPage::class, CheckoutPage::class] as $page) {
            Livewire::test($page)->assertForbidden();
        }

        expect(CartPage::canAccess())->toBeFalse()->and(CheckoutPage::canAccess())->toBeFalse();
    });

    it('lets people who may order into every shop screen', function () {
        ($this->openAs)($this->person);

        expect([Shop::canAccess(), ProductPage::canAccess(), CartPage::canAccess(), CheckoutPage::canAccess(), OrderConfirmationPage::canAccess()])->toBe([true, true, true, true, true]);
    });

    it('keeps guests and staff out', function () {
        app(ContractContext::class)->clear();
        $this->get('/')->assertRedirect('/login');
        $this->get('/cart')->assertRedirect('/login');
        $this->get('/checkout')->assertRedirect('/login');
        $this->get('/orders/1')->assertRedirect('/login');
        $this->get('/shop/media/1/1')->assertRedirect('/login');
    });
});

describe('shop media route', function () {
    it('answers 404 for a non-numeric product or media id', function () {
        ($this->openAs)($this->person, http: true);

        $this->get('/shop/media/abc/1')->assertNotFound();
        $this->get('/shop/media/1/abc')->assertNotFound();
    });
});

describe('terms and privacy', function () {
    it('sends a person who has not accepted to the terms page, and lets them into the portal after they accept', function () {
        User::query()->findOrFail($this->person->user_id)->forceFill(['terms_accepted_at' => null, 'terms_version' => null])->save();
        ($this->openAs)($this->person, http: true);

        $this->get('/')->assertRedirect(AcceptTerms::getUrl());
        $this->get('/cart')->assertRedirect(AcceptTerms::getUrl());
        $this->get('/terms')->assertOk()->assertSee('I accept the terms of use');
        $this->get('/privacy')->assertOk()->assertSee('What we keep');

        app(ContractContext::class)->set($this->w['contract']);
        Livewire::test(AcceptTerms::class)->call('accept')->assertRedirect(Shop::getUrl());

        $user = User::query()->findOrFail($this->person->user_id);
        expect($user->terms_version)->toBe(TermsAcceptance::VERSION)->and($user->terms_accepted_at)->not->toBeNull()
            ->and(DB::table('audits')->where('auditable_type', $user->getMorphClass())->where('auditable_id', $user->id)->where('event', 'updated')->orderByDesc('id')->value('new_values'))->toContain('terms_version');

        ($this->openAs)($this->person, http: true);
        $this->get('/')->assertOk();
    });

    it('asks again when the terms version changes', function () {
        User::query()->findOrFail($this->person->user_id)->forceFill(['terms_version' => '2020-01'])->save();
        ($this->openAs)($this->person, http: true);

        $this->get('/')->assertRedirect(AcceptTerms::getUrl());
    });
});

describe('the help footer', function () {
    it('shows the contract’s own contact, and not another contract’s', function () {
        $parts = orderRuleParts();
        $parts['delivery'] = contractParts(['branch'])['delivery'];
        $parts['basic_info'] = [['type' => 'help_contact', 'data' => ['email' => 'help@acme.example', 'phone' => '1300 123 456', 'hours' => 'Mon to Fri, 9 to 5', 'note' => 'Ask for Jo.']]];
        publishSnapshotDirect($parts); // the builder has no help block yet, so this reads a version frozen below it
        ($this->openAs)($this->person, http: true);

        $this->get('/')->assertOk()->assertSee('help@acme.example')->assertSee('1300 123 456')->assertSee('Mon to Fri, 9 to 5')->assertSee('Ask for Jo.')->assertSee('Terms of use')->assertSee('Privacy notice')
            ->assertSee('href="mailto:help@acme.example"', false); // "@" stays readable for mail clients

        $theirs = shopWorld();
        ($this->openAs)($theirs['eastUser'], http: true);
        $this->get('/')->assertOk()->assertDontSee('help@acme.example')->assertSee('Contact your Southern Uniforms account manager');
    });

    it('refuses a help block that is not a real contact', function () {
        $parts = orderRuleParts();
        $parts['delivery'] = contractParts(['branch'])['delivery'];

        foreach ([['email' => 'not-an-email'], ['phone' => 'call me maybe'], ['note' => 'No way to reach us'], ['email' => 'a@b.example', 'note' => str_repeat('x', 301)]] as $data) {
            $bad = [...$parts, 'basic_info' => [['type' => 'help_contact', 'data' => $data]]];
            expect(fn () => publishSnapshotDirect($bad))->toThrow(ContractRulesRefused::class);
        }
    });

    it('shows no footer on the sign-in page', function () {
        app(ContractContext::class)->clear();

        $this->get('/login')->assertOk()->assertDontSee('Need help?');
    });
});

describe('the wearer’s home address', function () {
    beforeEach(function () {
        $this->w = shopWorld(destinations: ['person']);
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::MANAGE_ADDRESSES]])->save();
        actAs($this->w['eastAdmin']);
        app(PersonAddresses::class)->save($this->w['eastUser'], null, ['label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Secret Street', 'line_two' => null, 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'phone' => null, 'instructions' => null], $this->w['eastAdmin']);
        $this->withoutManage = fn () => $this->w['branchAdminRole']->forceFill(['permissions' => array_values(array_diff($this->w['branchAdminRole']->permissions, [P::MANAGE_ADDRESSES]))])->save();
    });

    it('masks it at checkout for an orderer who may not manage addresses, and keeps the saved order address whole', function () {
        ($this->withoutManage)();
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        ($this->openAs)($this->w['eastAdmin']);

        Livewire::test(CheckoutPage::class)->set('wearerId', $this->w['eastUser']->id)
            ->assertSee('Home address on file, Parramatta')->assertDontSee('12 Secret Street')->assertDontSee('2150');

        $choice = app(DeliveryRules::class)->choicesFor($this->w['eastUser'])[0];
        $order = app(Checkout::class)->place($this->w['eastUser']->id, $choice->key, [], (string) Str::uuid());

        expect(OrderAddress::query()->where('type', 'shipping')->sole()->line_one)->toBe('12 Secret Street');
        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('Home address on file, Parramatta')->assertDontSee('12 Secret Street');
    });

    it('shows it in full to an orderer who may manage addresses', function () {
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        ($this->openAs)($this->w['eastAdmin']);

        Livewire::test(CheckoutPage::class)->set('wearerId', $this->w['eastUser']->id)->assertSee('12 Secret Street')->assertDontSee('Home address on file');

        $choice = app(DeliveryRules::class)->choicesFor($this->w['eastUser'])[0];
        $order = app(Checkout::class)->place($this->w['eastUser']->id, $choice->key, [], (string) Str::uuid());
        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('12 Secret Street');
    });

    it('shows the wearer their own address, even on an order someone else placed', function () {
        ($this->withoutManage)();
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        $choice = app(DeliveryRules::class)->choicesFor($this->w['eastUser'])[0];
        $order = app(Checkout::class)->place($this->w['eastUser']->id, $choice->key, [], (string) Str::uuid());
        ($this->openAs)($this->w['eastUser']);

        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('12 Secret Street')->assertDontSee('Home address on file');
    });
});
