<?php

use App\Auth\ClientPermissions as P;
use App\Exceptions\ContractMismatch;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Lunar\DataTypes\Price as PriceData;
use Lunar\DataTypes\ShippingOption;
use Lunar\Exceptions\Carts\CartException;
use Lunar\Listeners\CartSessionAuthListener;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;

const CART_PRICES = [1250, 1999];

/** Every cart and line (and the audit count), unscoped, to prove a refused action changed nothing. */
function cartData(bool $withAudits = true): string
{
    return json_encode([
        DB::table('lunar_carts')->orderBy('id')->get(),
        DB::table('lunar_cart_lines')->orderBy('id')->get(),
        $withAudits ? DB::table('audits')->count() : null,
    ]);
}

/** Runs $callback as $member, inside their contract, with the cart service. */
function asMember(Membership $member, Closure $callback): mixed
{
    actAs($member);

    return inContract($member->contract()->firstOrFail(), fn () => $callback(app(ContractCart::class)));
}

function gst(int $cents): int
{
    return (int) round($cents * 0.1);
}

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Channel::factory()->create(['default' => true]);
    $this->aud = Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    $taxClass = TaxClass::factory()->create(['default' => true]);
    $zone = TaxZone::factory()->create(['zone_type' => 'country', 'default' => true, 'price_display' => 'tax_exclusive']);
    TaxRateAmount::factory()->create([
        'tax_rate_id' => TaxRate::factory()->create(['tax_zone_id' => $zone->id, 'name' => 'GST'])->id,
        'tax_class_id' => $taxClass->id,
        'percentage' => 10,
    ]);

    $this->product = Product::factory()->create(['status' => 'published']);
    $this->shared = ProductVariant::factory()->for($this->product, 'product')->create(['sku' => 'SHARED', 'tax_class_id' => $taxClass->id]);
    // Selected by both contracts, priced only for the second.
    $this->extra = ProductVariant::factory()->for($this->product, 'product')->create(['sku' => 'EXTRA', 'tax_class_id' => $taxClass->id]);

    $this->worlds = [clientWorld(), clientWorld()];
    $this->groups = [];
    $this->prices = [];

    foreach ($this->worlds as $index => $world) {
        inContract($world['contract'], function () use ($index) {
            $group = CustomerGroup::query()->sole();
            $this->groups[] = $group;
            catalogueSelection($this->shared);
            catalogueSelection($this->extra);
            $this->prices[] = cataloguePrice($this->shared->id, $group->id, $this->aud->id, CART_PRICES[$index]);

            if ($index === 1) {
                cataloguePrice($this->extra->id, $group->id, $this->aud->id, 800);
            }
        });
    }

    app(ContractContext::class)->clear();
});

it('quotes one shared SKU at each contract\'s own price, in AUD cents with GST, through Lunar\'s pipeline', function (int $index) {
    $price = CART_PRICES[$index];
    $cart = asMember($this->worlds[$index]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 3));
    $line = $cart->lines->sole();

    expect($cart->currency->code)->toBe('AUD')
        ->and($line->unitPrice->value)->toBe($price)
        ->and($line->unitPriceInclTax->value)->toBe($price + gst($price))
        ->and($line->subTotal->value)->toBe($price * 3)
        ->and($line->taxAmount->value)->toBe(gst($price * 3))
        ->and($cart->subTotal->value)->toBe($price * 3)
        ->and($cart->taxTotal->value)->toBe(gst($price * 3))
        ->and($cart->discountTotal->value)->toBe(0)
        ->and($cart->total->value)->toBe($price * 3 + gst($price * 3));

    $again = asMember($this->worlds[$index]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1));
    expect($again->id)->toBe($cart->id)
        ->and($again->lines->sole()->quantity)->toBe(4)
        ->and($again->total->value)->toBe($price * 4 + gst($price * 4));
})->with([0, 1]);

it('keeps each member to their own cart, even inside one contract', function () {
    $world = $this->worlds[0];
    $east = asMember($world['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 2));
    $lineId = $east->lines->sole()->id;
    $before = cartData();

    asMember($world['westUser'], function (ContractCart $carts) use ($lineId) {
        expect($carts->view())->toBeNull()
            ->and(fn () => $carts->setQuantity($lineId, 9))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $carts->remove($lineId))->toThrow(ModelNotFoundException::class);
    });

    expect(cartData())->toBe($before);
});

it('refuses another contract\'s cart and lines by ID, in each direction, and leaves them unchanged', function (int $index) {
    $other = 1 - $index;
    $theirs = asMember($this->worlds[$other]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 2));
    $theirLine = $theirs->lines->sole();
    $before = cartData();

    asMember($this->worlds[$index]['eastUser'], function (ContractCart $carts) use ($theirs, $theirLine) {
        $mine = $carts->add($this->shared->id, 1);
        $snapshot = cartData();

        expect(Cart::query()->find($theirs->id))->toBeNull()
            ->and(CartLine::query()->find($theirLine->id))->toBeNull()
            ->and(Lunar\Models\Cart::query()->find($theirs->id))->toBeNull()
            ->and(Lunar\Models\CartLine::query()->find($theirLine->id))->toBeNull()
            ->and($mine->lines()->find($theirLine->id))->toBeNull()
            ->and(fn () => $carts->setQuantity($theirLine->id, 5))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $carts->remove($theirLine->id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $theirLine->forceFill(['quantity' => 5])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => $theirLine->refresh())->toThrow(ContractMismatch::class)
            ->and(fn () => $theirs->delete())->toThrow(ContractMismatch::class)
            ->and(fn () => (new CartLine)->forceFill([
                'cart_id' => $theirs->id, 'purchasable_type' => $this->shared->getMorphClass(), 'purchasable_id' => $this->shared->id, 'quantity' => 1,
            ])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => (new Cart)->forceFill([
                'membership_id' => $theirs->membership_id, 'currency_id' => $this->aud->id, 'channel_id' => Channel::getDefault()->id,
            ])->save())->toThrow(ContractMismatch::class)
            ->and(cartData())->toBe($snapshot);
    });

    expect(DB::table('lunar_cart_lines')->where('id', $theirLine->id)->value('quantity'))->toBe(2);
})->with([0, 1]);

it('refuses another contract\'s variant on your own cart, by the service or a direct write', function () {
    $foreign = ProductVariant::factory()->for($this->product, 'product')->create(['sku' => 'B-ONLY', 'tax_class_id' => $this->shared->tax_class_id]);
    inContract($this->worlds[1]['contract'], function () use ($foreign) {
        catalogueSelection($foreign);
        cataloguePrice($foreign->id, $this->groups[1]->id, $this->aud->id, 500);
    });

    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) use ($foreign) {
        $mine = $carts->add($this->shared->id, 1);
        $before = cartData();

        expect(fn () => $carts->add($foreign->id, 1))->toThrow(ModelNotFoundException::class)
            ->and(fn () => (new CartLine)->forceFill([
                'cart_id' => $mine->id, 'purchasable_type' => $foreign->getMorphClass(), 'purchasable_id' => $foreign->id, 'quantity' => 1,
            ])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => $mine->lines->sole()->forceFill(['purchasable_id' => $foreign->id])->save())->toThrow(ContractMismatch::class)
            ->and(cartData())->toBe($before);
    });

    asMember($this->worlds[1]['eastUser'], fn (ContractCart $carts) => expect($carts->add($foreign->id, 1)->total->value)->toBe(500 + gst(500)));
});

it('ignores forged amounts and takes no price from the browser or the stored line', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $line = $carts->add($this->shared->id, 2)->lines->sole();
        $line->forceFill(['meta' => ['unit_price' => 1, 'total' => 1]])->save();

        $cart = $carts->view();
        $cart->lines->sole()->unitPrice = new PriceData(1, $this->aud, 1);
        $cart->total = new PriceData(1, $this->aud, 1);
        $repriced = $carts->view();

        expect($repriced->lines->sole()->unitPrice->value)->toBe(1250)
            ->and($repriced->total->value)->toBe(2500 + gst(2500))
            ->and(fn () => new Cart(['membership_id' => 1, 'total' => 1]))->toThrow(MassAssignmentException::class)
            ->and((new CartLine(['quantity' => 3, 'cart_id' => 1, 'contract_id' => 2, 'purchasable_id' => 3]))->getAttributes())->toBe(['quantity' => 3]);
    });
});

it('reprices on every view and change after the contract price changes', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $carts->add($this->shared->id, 2);
        $this->prices[0]->update(['price' => 1400]);

        expect($carts->view()->total->value)->toBe(2800 + gst(2800))
            ->and($carts->add($this->shared->id, 1)->subTotal->value)->toBe(4200);
    });

    asMember($this->worlds[1]['eastUser'], fn (ContractCart $carts) => expect($carts->add($this->shared->id, 1)->subTotal->value)->toBe(1999));
});

it('marks a stale line unavailable with its reason, prices only the rest, and lets the member remove it', function (string $cause, string $reason) {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) use ($cause, $reason) {
        $carts->add($this->shared->id, 1);
        $other = ProductVariant::factory()->for(Product::factory()->create(['status' => 'published']), 'product')
            ->create(['tax_class_id' => $this->shared->tax_class_id]);
        catalogueSelection($other);
        cataloguePrice($other->id, $this->groups[0]->id, $this->aud->id, 300);
        $cart = $carts->add($other->id, 1);
        [$stale, $valid] = [$cart->lines->firstWhere('purchasable_id', $this->shared->id), $cart->lines->firstWhere('purchasable_id', $other->id)];

        match ($cause) {
            'link' => $this->prices[0]->delete() && ContractProductVariant::query()->where('product_variant_id', $this->shared->id)->sole()->delete(),
            'unpublished' => $this->product->update(['status' => 'draft']),
            'price' => $this->prices[0]->delete(),
            'pack' => $this->shared->update(['unit_quantity' => 3]),
        };
        $before = cartData();
        $viewed = $carts->view();

        expect($viewed->lines->pluck('id')->all())->toBe([$valid->id])
            ->and(collect($viewed->unavailableLines)->pluck('id')->all())->toBe([$stale->id])
            ->and($viewed->unavailableLines[0]->unavailableReason)->toBe($reason)
            ->and($viewed->unavailableLines[0]->total)->toBeNull()
            ->and($viewed->subTotal->value)->toBe(300)
            ->and($viewed->total->value)->toBe(300 + gst(300))
            ->and(fn () => $carts->assertCheckoutReady())->toThrow(CartRefused::class)
            ->and(fn () => $carts->setQuantity($stale->id, 4))->toThrow(Exception::class)
            ->and(fn () => $carts->add($this->shared->id, 1))->toThrow(Exception::class)
            ->and(cartData())->toBe($before);

        $changed = $carts->setQuantity($valid->id, 4);
        expect($changed->subTotal->value)->toBe(1200)
            ->and(collect($changed->unavailableLines)->pluck('id')->all())->toBe([$stale->id])
            ->and(DB::table('lunar_cart_lines')->where('id', $stale->id)->exists())->toBeTrue();

        $cleaned = $carts->remove($stale->id);
        expect($cleaned->lines->pluck('id')->all())->toBe([$valid->id])
            ->and($cleaned->unavailableLines)->toBe([])
            ->and($cleaned->total->value)->toBe(1200 + gst(1200))
            ->and($carts->assertCheckoutReady()->id)->toBe($cleaned->id);
    });
})->with([
    'removed catalogue link' => ['link', 'Your contract no longer offers this item.'],
    'unpublished product' => ['unpublished', 'This item is no longer available.'],
    'missing price' => ['price', 'This item has no price for your contract.'],
    'pack variant' => ['pack', 'Pack pricing is not supported yet.'],
]);

it('keeps a stale line in one contract from affecting the other contract\'s cart', function () {
    $theirs = asMember($this->worlds[1]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1));
    asMember($this->worlds[0]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1));
    inContract($this->worlds[0]['contract'], fn () => $this->prices[0]->delete());

    $mine = asMember($this->worlds[0]['eastUser'], fn (ContractCart $carts) => $carts->view());
    $staleId = $mine->unavailableLines[0]->id;
    $viewed = asMember($this->worlds[1]['eastUser'], function (ContractCart $carts) use ($staleId) {
        expect(fn () => $carts->remove($staleId))->toThrow(ModelNotFoundException::class);

        return $carts->view();
    });

    expect($viewed->id)->toBe($theirs->id)
        ->and($viewed->unavailableLines)->toBe([])
        ->and($viewed->subTotal->value)->toBe(1999)
        ->and(DB::table('lunar_cart_lines')->where('id', $staleId)->exists())->toBeTrue();
});

it('locks the cart line FOR UPDATE when it removes the line for good', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $line = $carts->add($this->shared->id, 1)->lines->sole();
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update$/', $query->sql, $wording) === 1 && str_contains($query->sql, 'from "lunar_cart_lines"')) {
                $locks[] = $wording[0];
            }
        });

        $carts->remove($line->id);

        expect($locks[0])->toBe('for update');
    });
});

it('refuses checkout for an empty or missing cart', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        expect(fn () => $carts->assertCheckoutReady())->toThrow(CartRefused::class);
        $line = $carts->add($this->shared->id, 1)->lines->sole();
        $carts->remove($line->id);
        expect(fn () => $carts->assertCheckoutReady())->toThrow(CartRefused::class);
    });
});

it('refuses a pack variant when added, and prices nothing per pack', function () {
    $this->shared->update(['unit_quantity' => 3]);

    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $before = cartData();
        expect(fn () => $carts->add($this->shared->id, 1))->toThrow(CartRefused::class, 'Pack pricing is not supported yet.')
            ->and(cartData())->toBe($before);
    });
});

it('refuses a pack variant in the price pipeline itself', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $id = $carts->add($this->shared->id, 1)->id;
        $this->shared->update(['unit_quantity' => 3]);

        expect(fn () => Cart::query()->with(config('lunar.cart.eager_load'))->findOrFail($id)->recalculate())
            ->toThrow(CartRefused::class, 'Pack pricing is not supported yet.');
    });
});

it('refuses a variant with no price for this contract\'s group while another group has one', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $before = cartData();
        expect(fn () => $carts->add($this->extra->id, 1))->toThrow(CartException::class)
            ->and(cartData())->toBe($before);
    });

    asMember($this->worlds[1]['eastUser'], fn (ContractCart $carts) => expect($carts->add($this->extra->id, 1)->subTotal->value)->toBe(800));
});

it('stores prices excluding GST whatever the environment says', function () {
    $env = 'LUNAR_STORE_INCLUSIVE_OF_TAX';
    putenv("{$env}=true");
    $_ENV[$env] = $_SERVER[$env] = 'true';

    try {
        expect(config('lunar.pricing.stored_inclusive_of_tax'))->toBeFalse()
            ->and((require config_path('lunar/pricing.php'))['stored_inclusive_of_tax'])->toBeFalse()
            ->and((require base_path('vendor/lunarphp/core/config/pricing.php'))['stored_inclusive_of_tax'])->toBeTrue();
    } finally {
        putenv($env);
        unset($_ENV[$env], $_SERVER[$env]);
    }
});

it('keeps Lunar\'s quantity and stock validation and leaves data unchanged when it refuses', function () {
    $this->shared->refresh()->update(['purchasable' => 'in_stock', 'stock' => 3]);

    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $line = $carts->add($this->shared->id, 2)->lines->sole();
        $before = cartData();

        expect(fn () => $carts->add($this->shared->id, 0))->toThrow(CartRefused::class)
            ->and(fn () => $carts->add($this->shared->id, -5))->toThrow(CartRefused::class)
            ->and(fn () => $carts->add($this->shared->id, 2))->toThrow(CartException::class)
            ->and(fn () => $carts->setQuantity($line->id, 0))->toThrow(CartException::class)
            ->and(fn () => $carts->setQuantity($line->id, 4))->toThrow(CartException::class)
            ->and(cartData())->toBe($before)
            ->and($carts->setQuantity($line->id, 3)->subTotal->value)->toBe(3750);
    });
});

it('allows members who may order and refuses everyone else on every cart action', function () {
    $world = $this->worlds[0];
    $line = asMember($world['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1))->lines->sole();
    $before = cartData(withAudits: false);

    $refusedEach = function (?Membership $member) use ($world, $line) {
        $member === null ? auth()->guard('web')->forgetUser() : actAs($member);
        inContract($world['contract'], function () use ($line) {
            $carts = app(ContractCart::class);
            expect(fn () => $carts->view())->toThrow(AuthorizationException::class)
                ->and(fn () => $carts->add($this->shared->id, 1))->toThrow(AuthorizationException::class)
                ->and(fn () => $carts->setQuantity($line->id, 2))->toThrow(AuthorizationException::class)
                ->and(fn () => $carts->remove($line->id))->toThrow(AuthorizationException::class);
        });
    };

    $noOrdering = inContract($world['contract'], fn () => clientMember($world['east'], ClientRole::factory()->create([
        'name' => 'Viewer', 'level' => 20, 'permissions' => [P::VIEW_PEOPLE],
    ])));
    $refusedEach($noOrdering);

    $deactivated = $world['westUser'];
    inContract($world['contract'], fn () => $deactivated->forceFill(['deactivated_at' => now()])->save());
    $refusedEach($deactivated);

    $noMfa = $world['westAdmin'];
    User::query()->findOrFail($noMfa->user_id)->forceFill(['app_authentication_secret' => null])->save();
    $refusedEach($noMfa);

    $refusedEach(null);
    signedIn(staffMember());
    $refusedEach(null);

    // The contract no longer allows ordering: the ceiling has no own orders, and Who can order is "People order for themselves",
    // so the publish leaves ordering for others out too. The cart's own member and the main admin are refused.
    inContract($world['contract'], fn () => publishContractVersion([...orderRuleParts(whoOrders: 'people'), 'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => [P::VIEW_PEOPLE]]]]], legacy: true));
    $refusedEach($world['eastUser']);
    $refusedEach($world['owner']);

    expect(cartData(withAudits: false))->toBe($before);
});

it('audits cart and line changes with the member as actor, and rolls back if the audit fails', function () {
    $member = $this->worlds[0]['eastUser'];

    asMember($member, function (ContractCart $carts) use ($member) {
        $line = $carts->add($this->shared->id, 1)->lines->sole();
        $carts->setQuantity($line->id, 3);
        $carts->remove($line->id);

        $audits = Audit::query()->where('auditable_type', (new CartLine)->getMorphClass())->where('auditable_id', $line->id)->orderBy('id')->get();
        expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
            ->and($audits[1]->old_values)->toBe(['quantity' => 1])
            ->and($audits[1]->new_values)->toBe(['quantity' => 3])
            ->and($audits->pluck('contract_id')->unique()->all())->toBe([$member->contract_id])
            ->and($audits->pluck('user_id')->unique()->all())->toBe([$member->user_id])
            ->and(Audit::query()->where('auditable_type', (new Cart)->getMorphClass())->where('event', 'created')->count())->toBe(1);

        $before = cartData();
        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => $carts->add($this->shared->id, 1))->toThrow(RuntimeException::class, 'audit unavailable')
            ->and(cartData())->toBe($before);
    });

    inContract($this->worlds[1]['contract'], fn () => expect(Audit::query()->where('auditable_type', (new CartLine)->getMorphClass())->exists())->toBeFalse());
    expect(Artisan::call('audit:verify'))->toBe(0);
});

it('refuses Lunar\'s own cart actions, bulk writes and quiet writes', function () {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) {
        $cart = $carts->add($this->shared->id, 1);
        $line = $cart->lines->sole();
        $before = cartData();

        expect(fn () => $cart->updateLine($line->id, 9))->toThrow(LogicException::class)
            ->and(fn () => $cart->remove($line->id))->toThrow(LogicException::class)
            ->and(fn () => $cart->add($this->shared, 1))->toThrow(LogicException::class)
            ->and(fn () => $cart->clear())->toThrow(LogicException::class)
            ->and(fn () => CartLine::query()->update(['quantity' => 9]))->toThrow(LogicException::class)
            ->and(fn () => $cart->lines()->delete())->toThrow(LogicException::class)
            ->and(fn () => Cart::query()->insert(['currency_id' => $this->aud->id]))->toThrow(LogicException::class)
            ->and(fn () => $line->increment('quantity'))->toThrow(LogicException::class)
            ->and(fn () => $line->updateQuietly(['quantity' => 9]))->toThrow(LogicException::class)
            ->and(fn () => (new Lunar\Models\CartLine)->forceFill(['cart_id' => $cart->id])->save())->toThrow(LogicException::class)
            ->and(cartData())->toBe($before);
    });
});

it('refuses Lunar\'s address, shipping, tax zone and order writers on a contract cart', function (string $method) {
    asMember($this->worlds[0]['eastUser'], function (ContractCart $carts) use ($method) {
        $cart = $carts->add($this->shared->id, 1);
        $before = cartData();
        $address = ['first_name' => 'A', 'line_one' => '1 Street', 'city' => 'Sydney', 'postcode' => '2000', 'country_id' => 1];
        $option = (new ReflectionClass(ShippingOption::class))->newInstanceWithoutConstructor();

        $call = match ($method) {
            'addAddress' => fn () => $cart->addAddress($address, 'shipping'),
            'setShippingAddress' => fn () => $cart->setShippingAddress($address),
            'setBillingAddress' => fn () => $cart->setBillingAddress($address),
            'setShippingOption' => fn () => $cart->setShippingOption($option),
            'setTaxZone' => fn () => $cart->setTaxZone(TaxZone::query()->first()),
            'createOrder' => fn () => $cart->createOrder(),
        };

        expect($call)->toThrow(LogicException::class, 'Change contract carts through')
            ->and(cartData())->toBe($before);
    });
})->with(['addAddress', 'setShippingAddress', 'setBillingAddress', 'setShippingOption', 'setTaxZone', 'createOrder']);

it('never attaches or merges a session cart at sign-in', function () {
    foreach ([Login::class, Logout::class] as $event) {
        expect(collect(Event::getRawListeners()[$event] ?? [])->contains(fn (mixed $listener) => is_array($listener) && $listener[0] === CartSessionAuthListener::class))->toBeFalse();
    }
});

it('enforces contract, membership and member-only cart rules in the database', function () {
    $mine = asMember($this->worlds[0]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1));
    $theirs = asMember($this->worlds[1]['eastUser'], fn (ContractCart $carts) => $carts->add($this->shared->id, 1));
    $line = $mine->lines->sole();
    $lines = DB::table('lunar_cart_lines');
    $carts = DB::table('lunar_carts');
    $tryEach = fn (array $attempts) => collect($attempts)->each(fn (Closure $attempt) => expect(fn () => DB::transaction($attempt))->toThrow(QueryException::class));

    $tryEach([
        fn () => (clone $lines)->where('id', $line->id)->update(['cart_id' => $theirs->id]),
        fn () => (clone $lines)->where('id', $line->id)->update(['contract_id' => $theirs->contract_id]),
        fn () => (clone $lines)->insert([
            'contract_id' => $theirs->contract_id, 'cart_id' => $mine->id, 'purchasable_type' => 'product_variant',
            'purchasable_id' => $this->extra->id, 'quantity' => 1,
        ]),
        fn () => (clone $lines)->insert([
            'contract_id' => $mine->contract_id, 'cart_id' => $mine->id, 'purchasable_type' => 'product_variant',
            'purchasable_id' => $this->shared->id, 'quantity' => 1,
        ]),
        fn () => (clone $lines)->where('id', $line->id)->update(['quantity' => 0]),
        fn () => (clone $lines)->where('id', $line->id)->update(['purchasable_type' => 'product']),
        fn () => (clone $carts)->where('id', $mine->id)->update(['membership_id' => $theirs->membership_id]),
        fn () => (clone $carts)->where('id', $mine->id)->update(['contract_id' => $theirs->contract_id]),
        fn () => (clone $carts)->where('id', $mine->id)->update(['user_id' => $this->worlds[0]['eastUser']->user_id]),
        fn () => (clone $carts)->where('id', $mine->id)->update(['coupon_code' => 'FREE']),
        fn () => (clone $carts)->where('id', $mine->id)->update(['merged_id' => $mine->id]),
        fn () => (clone $carts)->insert([
            'contract_id' => $mine->contract_id, 'membership_id' => $mine->membership_id,
            'currency_id' => $this->aud->id, 'channel_id' => $mine->channel_id,
        ]),
    ]);
});
