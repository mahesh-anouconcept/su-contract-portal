<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\PersonAddresses;
use App\Enums\OrderState;
use App\Exceptions\ContractMismatch;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Lunar\Models\Order;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Price;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Models\PersonAddress;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\OrderRefused;
use App\Orders\OrderStates;
use App\Orders\OrderSummary;
use App\Orders\SavedOrderLines;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;
use Spatie\LaravelBlink\BlinkFacade;
use Tests\Support\StubOrderLines;

const GST_PRICE = 1100; // $10.00 plus GST

beforeEach(function () {
    $this->w = shopWorld();
    $this->person = $this->w['eastUser'];
    $this->key = fn (): string => (string) Str::uuid();
    $this->branch = fn (): string => 'branch:'.$this->w['east']->id;
    $this->place = fn (?Membership $wearer = null, ?string $key = null, array $fields = []) => app(Checkout::class)
        ->place(($wearer ?? $this->person)->id, ($this->branch)(), $fields, $key ?? ($this->key)());
});

describe('the journey', function () {
    it('places an order the allowance fully covers, reserves it and sends it on', function () {
        stockCart($this->person, $this->w['tops'], 2);
        $order = ($this->place)();

        $lines = OrderLine::query()->orderBy('id')->get();
        $lunar = Order::query()->sole();

        expect($order->state)->toBe(OrderState::Approved)
            ->and($order->buyer_membership_id)->toBe($this->person->id)
            ->and($order->wearer_membership_id)->toBe($this->person->id)
            ->and($order->employer_total_cents)->toBe(2 * GST_PRICE)
            ->and($order->card_total_cents)->toBe(0)
            ->and($order->gst_total_cents)->toBe(200)
            ->and($lines)->toHaveCount(1)
            ->and($lines[0]->only(['line_type', 'payer', 'quantity', 'unit_price', 'sub_total', 'tax_total', 'total', 'product_id', 'allowance_group_id', 'membership_id', 'contract_version_id']))->toBe([
                'line_type' => 'product', 'payer' => 'employer', 'quantity' => 2, 'unit_price' => GST_PRICE, 'sub_total' => 2000, 'tax_total' => 200, 'total' => 2200,
                'product_id' => $this->w['topsProduct'], 'allowance_group_id' => $this->w['group']->id, 'membership_id' => $this->person->id, 'contract_version_id' => $this->w['version']->id,
            ])
            ->and($lunar->only(['sub_total', 'tax_total', 'total', 'contract_id']))->toBe(['sub_total' => 2000, 'tax_total' => 200, 'total' => 2200, 'contract_id' => $this->w['contract']->id])
            ->and(balanceOf($this->person, $this->w['group'])->available)->toBe(0)
            ->and(balanceOf($this->person, $this->w['group'])->reserved)->toBe(2)
            ->and(Cart::query()->whereNull('completed_at')->count())->toBe(0)
            ->and(Cart::query()->count())->toBe(1)
            ->and(OrderAddress::query()->pluck('type')->sort()->values()->all())->toBe(['billing', 'shipping'])
            ->and($order->version->id)->toBe($this->w['version']->id);
    });

    it('splits a mixed order: the allowance covers what it can and the person pays the rest by card', function () {
        stockCart($this->person, $this->w['tops'], 3);
        stockCart($this->person, $this->w['cap'], 1);
        $order = ($this->place)();
        $lines = OrderLine::query()->orderBy('id')->get()->map->only(['payer', 'quantity', 'allowance_group_id', 'total'])->all();

        expect($order->state)->toBe(OrderState::AwaitingPayment)
            ->and($lines)->toBe([
                ['payer' => 'employer', 'quantity' => 2, 'allowance_group_id' => $this->w['group']->id, 'total' => 2200],
                ['payer' => 'employee', 'quantity' => 1, 'allowance_group_id' => null, 'total' => 1100],
                ['payer' => 'employee', 'quantity' => 1, 'allowance_group_id' => null, 'total' => 550],
            ])
            ->and([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([2200, 1650, 350])
            ->and(balanceOf($this->person, $this->w['group'])->reserved)->toBe(2);
    });

    it('keeps an order’s total equal to the sum of its lines, in every column', function () {
        stockCart($this->person, $this->w['tops'], 3);
        stockCart($this->person, $this->w['cap'], 2);
        $order = ($this->place)();
        $sum = fn (string $column): int => (int) OrderLine::query()->where('order_id', $order->order_id)->sum($column);
        $lunar = Order::query()->findOrFail($order->order_id);

        expect($lunar->total)->toBe($sum('total'))->and($lunar->sub_total)->toBe($sum('sub_total'))->and($lunar->tax_total)->toBe($sum('tax_total'))
            ->and($order->employer_total_cents + $order->card_total_cents)->toBe($sum('total'))
            ->and($order->gst_total_cents)->toBe($sum('tax_total'))
            ->and(OrderLine::query()->get()->every(fn (OrderLine $line): bool => $line->total === $line->unit_price * $line->quantity && $line->sub_total + $line->tax_total === $line->total))->toBeTrue();
    });

    it('stores the contract’s checkout fields and a copy of the address', function () {
        $this->w = shopWorld(fields: [orderField('po_number', required: true)]);
        stockCart($this->w['eastUser'], $this->w['tops'], 1);
        $order = app(Checkout::class)->place($this->w['eastUser']->id, 'branch:'.$this->w['east']->id, [fieldKey('po_number') => 'PO-77', 'junk' => 'ignored'], ($this->key)());
        $east = $this->w['east']->refresh();
        giveAddress($east, ['address_line_one' => '99 Changed Road']);

        expect($order->checkout_fields)->toHaveCount(1)->and($order->checkout_fields[0]['value'])->toBe('PO-77')
            ->and(OrderAddress::query()->where('type', 'shipping')->sole()->line_one)->toBe('1 East Street');
    });

    it('writes an audit for the order, its lines, addresses, state change and the allowance', function () {
        stockCart($this->person, $this->w['tops'], 2);
        $order = ($this->place)();
        $audited = fn (string $class): int => Audit::query()->where('auditable_type', (new $class)->getMorphClass())->where('event', 'created')->count();

        expect($audited(Order::class))->toBe(1)->and($audited(OrderLine::class))->toBe(1)->and($audited(OrderAddress::class))->toBe(2)
            ->and(Audit::query()->where('auditable_type', $order->getMorphClass())->where('auditable_id', $order->id)->exists())->toBeTrue()
            ->and(DB::table('order_state_changes')->where('order_id', $order->order_id)->count())->toBeGreaterThan(0)
            ->and(DB::table('allowance_entries')->where('type', 'reserve')->count())->toBe(2)
            ->and(Audit::query()->where('auditable_type', (new Cart)->getMorphClass())->where('event', 'updated')->exists())->toBeTrue();
    });
});

describe('what the browser can not decide', function () {
    it('prices every line from the contract’s price list, whatever the stored cart line says', function () {
        stockCart($this->person, $this->w['cap'], 2);
        $line = DB::table('lunar_cart_lines')->first();
        DB::table('lunar_cart_lines')->where('id', $line->id)->update(['meta' => json_encode(['unit_price' => 1, 'total' => 1, 'payer' => 'employer'])]);
        $order = ($this->place)();

        expect($order->card_total_cents)->toBe(1100)->and(OrderLine::query()->sole()->payer)->toBe('employee');
    });

    it('refuses a delivery key the contract does not offer, and changes nothing', function () {
        stockCart($this->person, $this->w['tops'], 1);
        $west = $this->w['west']->id;
        giveAddress($this->w['west']);
        $before = checkoutData();

        foreach (['branch:'.$west, 'branch:999999', 'person:1', 'sub_agent:'.$this->w['east']->id, 'garbage', ''] as $key) {
            expect(fn () => app(Checkout::class)->place($this->person->id, $key, [], ($this->key)()))->toThrow(ContractRulesRefused::class);
        }

        expect(checkoutData())->toBe($before);
    });

    it('refuses a malformed checkout key', function () {
        stockCart($this->person, $this->w['tops'], 1);

        expect(fn () => app(Checkout::class)->place($this->person->id, ($this->branch)(), [], 'not-a-uuid'))->toThrow(OrderRefused::class);
    });

    it('does not let the browser name a payer, a price or a quantity: place() has no such input', function () {
        $signature = (new ReflectionMethod(Checkout::class, 'place'))->getParameters();

        expect(array_map(fn ($parameter): string => $parameter->getName(), $signature))->toBe(['wearerId', 'deliveryKey', 'fields', 'checkoutKey', 'previewFingerprint']); // the fingerprint is a hash of what was shown, never an amount
    });
});

describe('refusals change nothing', function () {
    it('blocks checkout while the cart holds a stale line, then lets it through once removed', function () {
        stockCart($this->person, $this->w['tops'], 1);
        stockCart($this->person, $this->w['cap'], 1);
        Price::query()->where('priceable_id', $this->w['cap']->id)->firstOrFail()->delete();
        $before = checkoutData();

        expect(fn () => ($this->place)())->toThrow(CartRefused::class, 'unavailable')
            ->and(fn () => app(Checkout::class)->preview($this->person))->toThrow(CartRefused::class)
            ->and(checkoutData())->toBe($before);

        $stale = collect(app(ContractCart::class)->view()->unavailableLines)->sole();
        app(ContractCart::class)->remove($stale->id);

        expect(($this->place)()->state)->toBe(OrderState::Approved);
    });

    it('refuses an empty cart', function () {
        actAs($this->person);

        expect(fn () => ($this->place)())->toThrow(CartRefused::class, 'empty');
    });

    it('refuses card extras on a contract that does not allow them, with no reserve and no order', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => false]);
        stockCart($w['eastUser'], $w['tops'], 3);
        $before = checkoutData();

        expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], ($this->key)()))->toThrow(OrderRefused::class, 'Remove 1')
            ->and(checkoutData())->toBe($before);
    });

    it('rolls everything back when a contract field is wrong, after the order was written', function () {
        $w = shopWorld(fields: [orderField('po_number', required: true)]);
        stockCart($w['eastUser'], $w['tops'], 2);
        $before = checkoutData();

        expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], ($this->key)()))->toThrow(ValidationException::class)
            ->and(checkoutData())->toBe($before)
            ->and(balanceOf($w['eastUser'], $w['group'])->reserved)->toBe(0);
    });

    it('rolls everything back, including the reserve and the order, if the last step of submit fails', function () {
        stockCart($this->person, $this->w['tops'], 3);
        $before = checkoutData();
        OrderStateChange::creating(fn () => throw new RuntimeException('The last step failed.'));

        expect(fn () => ($this->place)())->toThrow(RuntimeException::class, 'last step')
            ->and(checkoutData())->toBe($before)
            ->and(balanceOf($this->person, $this->w['group'])->reserved)->toBe(0)
            ->and(Cart::query()->whereNull('completed_at')->count())->toBe(1);
    });

    it('refuses a contract whose first version has not started, and says when it opens', function () {
        $w = shopWorld();
        stockCart($w['eastUser'], $w['tops'], 1);
        $opens = now('Australia/Sydney')->format('d/m/Y'); // the first version started today (Sydney)
        $this->travelTo(now()->subDays(2));
        $before = checkoutData();

        expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], ($this->key)()))->toThrow(OrderRefused::class, "Ordering opens on {$opens}")
            ->and(checkoutData())->toBe($before);
    });

    it('refuses a contract that was never published: nobody holds any permission before the first version', function () {
        $w = shopWorld(publish: false);
        $before = checkoutData();

        // The cart refuses first, and a direct checkout call is refused too.
        expect(fn () => stockCart($w['eastUser'], $w['tops'], 1))->toThrow(AuthorizationException::class)
            ->and(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], ($this->key)()))->toThrow(AuthorizationException::class)
            ->and(checkoutData())->toBe($before);
    });
});

describe('one order per checkout', function () {
    it('gives the same order back for a double submit and reserves the allowance once', function () {
        stockCart($this->person, $this->w['tops'], 2);
        $key = ($this->key)();
        $first = ($this->place)(null, $key);
        $second = ($this->place)(null, $key);

        expect($second->id)->toBe($first->id)
            ->and(Order::query()->count())->toBe(1)
            ->and(DB::table('allowance_entries')->where('type', 'reserve')->count())->toBe(2)
            ->and(OrderLine::query()->count())->toBe(1);
    });

    it('does not hand one person’s order to another who reuses the key', function () {
        stockCart($this->person, $this->w['tops'], 1);
        $key = ($this->key)();
        ($this->place)(null, $key);
        stockCart($this->w['westUser'], $this->w['tops'], 1);
        giveAddress($this->w['west']);

        actAs($this->w['westUser']);
        expect(fn () => app(Checkout::class)->place($this->w['westUser']->id, 'branch:'.$this->w['west']->id, [], $key))->toThrow(ModelNotFoundException::class);
    });

    it('is also one order per key in the database', function () {
        stockCart($this->person, $this->w['tops'], 1);
        $order = ($this->place)();
        $detail = DB::table('order_details')->where('order_id', $order->order_id)->first();

        expect(dbRefuses(fn () => DB::table('order_details')->insert([
            'contract_id' => $detail->contract_id, 'order_id' => StubOrderLines::order($detail->contract_id), 'contract_version_id' => $detail->contract_version_id,
            'checkout_key' => $detail->checkout_key, 'created_at' => now(), 'updated_at' => now(),
        ])))->toBeTrue();
    });
});

describe('who may order', function () {
    it('refuses a person with no ordering permission', function () {
        $role = ClientRole::factory()->create(['name' => 'Viewer', 'level' => 5, 'permissions' => [P::VIEW_PEOPLE]]);
        $viewer = clientMember($this->w['east'], $role);
        stockCart($this->person, $this->w['tops'], 1);
        actAs($viewer);
        $before = checkoutData();

        expect(fn () => ($this->place)($viewer))->toThrow(AuthorizationException::class)->and(checkoutData())->toBe($before);
    });

    it('refuses ordering for someone else without the permission, and for people the buyer cannot see', function () {
        stockCart($this->w['eastAdmin'], $this->w['tops'], 1);
        giveAddress($this->w['west']);
        $before = checkoutData();

        expect(fn () => ($this->place)($this->person))->toThrow(AuthorizationException::class)
            ->and(checkoutData())->toBe($before);

        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        $before = checkoutData();

        expect(fn () => app(Checkout::class)->place($this->w['westUser']->id, 'branch:'.$this->w['west']->id, [], ($this->key)()))->toThrow(AuthorizationException::class)
            ->and(fn () => app(Checkout::class)->place($this->w['owner']->id, ($this->branch)(), [], ($this->key)()))->toThrow(AuthorizationException::class)
            ->and(checkoutData())->toBe($before);
    });

    it('lets an admin order for someone below them, using the wearer’s allowance and keeping both names', function () {
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        stockCart($this->w['eastAdmin'], $this->w['tops'], 2);
        $order = ($this->place)($this->person);

        expect($order->buyer_membership_id)->toBe($this->w['eastAdmin']->id)->and($order->wearer_membership_id)->toBe($this->person->id)
            ->and(balanceOf($this->person, $this->w['group'])->reserved)->toBe(2)
            ->and(balanceOf($this->w['eastAdmin'], $this->w['group'])->reserved)->toBe(0)
            ->and(OrderLine::query()->sole()->membership_id)->toBe($this->person->id);
    });

    it('adds the wearer’s first address inline before ordering for someone with none', function () {
        $w = shopWorld(destinations: ['person']);
        $w['branchAdminRole']->forceFill(['permissions' => [...$w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS, P::MANAGE_ADDRESSES]])->save();
        stockCart($w['eastAdmin'], $w['tops'], 1);
        actAs($w['eastAdmin']);

        expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'person:new', [], ($this->key)()))->toThrow(ContractRulesRefused::class)
            ->and(app(Checkout::class)->preview($w['eastUser'])->needsAddress())->toBeTrue();

        $choice = app(DeliveryRules::class)->saveAddress($w['eastUser'], [
            'label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Smith Street', 'line_two' => null, 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150',
        ]);
        $order = app(Checkout::class)->place($w['eastUser']->id, $choice->key, [], ($this->key)());

        expect(PersonAddress::query()->where('membership_id', $w['eastUser']->id)->count())->toBe(1)
            ->and(OrderAddress::query()->where('type', 'shipping')->sole()->line_one)->toBe('12 Smith Street')
            ->and($order->wearer_membership_id)->toBe($w['eastUser']->id);
    });

    it('bills the buyer’s own address, not the wearer’s home address, when a manager orders for someone with card lines', function () {
        $w = shopWorld(destinations: ['branch', 'person']);
        $w['branchAdminRole']->forceFill(['permissions' => [...$w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS, P::MANAGE_ADDRESSES]])->save();
        $manager = actAs($w['eastAdmin']);
        app(PersonAddresses::class)->save($w['eastUser'], null, ['label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Wearer Street', 'line_two' => null, 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'phone' => null, 'instructions' => null], $manager);
        app(PersonAddresses::class)->save($manager, null, ['label' => 'Work', 'recipient' => 'Boss Manager', 'line_one' => '99 Manager Road', 'line_two' => null, 'suburb' => 'Sydney', 'state' => 'NSW', 'postcode' => '2000', 'phone' => null, 'instructions' => null], $manager);
        stockCart($w['eastAdmin'], $w['cap'], 1);

        app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], ($this->key)());
        $billing = OrderAddress::query()->where('type', 'billing')->sole();

        expect($billing->line_one)->toBe('99 Manager Road')->and($billing->line_one)->not->toBe('12 Wearer Street');
    });

    it('refuses an unaccepted terms and privacy notice, on the server', function () {
        stockCart($this->person, $this->w['tops'], 1);
        User::query()->findOrFail($this->person->user_id)->forceFill(['terms_accepted_at' => null, 'terms_version' => null])->save();
        actAs($this->person);
        $before = checkoutData();

        expect(fn () => ($this->place)())->toThrow(AuthorizationException::class, 'terms')->and(checkoutData())->toBe($before);
    });
});

describe('another contract', function () {
    beforeEach(function () {
        app(ContractContext::class)->clear();
        $this->theirs = shopWorld();
        stockCart($this->theirs['eastUser'], $this->theirs['tops'], 1);
        $this->theirOrder = app(Checkout::class)->place($this->theirs['eastUser']->id, 'branch:'.$this->theirs['east']->id, [], ($this->key)());
        $this->theirLine = OrderLine::query()->sole();
        $this->theirCart = Cart::query()->sole();
        app(ContractContext::class)->set($this->w['contract']);
    });

    it('can not read, change or reach their orders, lines, addresses or carts by id', function () {
        expect(Order::query()->find($this->theirOrder->order_id))->toBeNull()
            ->and(Lunar\Models\Order::query()->find($this->theirOrder->order_id))->toBeNull()
            ->and(OrderLine::query()->find($this->theirLine->id))->toBeNull()
            ->and(Lunar\Models\OrderLine::query()->find($this->theirLine->id))->toBeNull()
            ->and(OrderAddress::query()->where('order_id', $this->theirOrder->order_id)->count())->toBe(0)
            ->and(OrderDetail::query()->find($this->theirOrder->id))->toBeNull()
            ->and(Cart::query()->find($this->theirCart->id))->toBeNull()
            ->and(app(SavedOrderLines::class)->ofOrder($this->theirOrder->order_id))->toBe([])
            ->and(app(SavedOrderLines::class)->lockForLine($this->theirLine->id))->toBeNull()
            ->and(fn () => app(OrderSummary::class)->for($this->theirOrder->order_id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(OrderStates::class)->lock($this->theirOrder->order_id))->toThrow(ModelNotFoundException::class);
    });

    it('refuses writes and attachments across contracts, in code and in the database', function () {
        $order = DB::table('lunar_orders')->where('id', $this->theirOrder->order_id)->first();

        expect(fn () => (new OrderLine)->forceFill(['order_id' => $order->id])->save())->toThrow(ContractMismatch::class)
            ->and(dbRefuses(fn () => StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->w['topsProduct'], 1, [], $order->id)))->toBeTrue() // my line on their order
            ->and(dbRefuses(fn () => DB::table('lunar_order_addresses')->insert(['contract_id' => $this->w['contract']->id, 'order_id' => $order->id, 'type' => 'shipping', 'created_at' => now(), 'updated_at' => now()])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('lunar_transactions')->insert(['contract_id' => $this->w['contract']->id, 'order_id' => $order->id, 'success' => true, 'driver' => 'x', 'amount' => 1, 'reference' => 'x', 'status' => 'x', 'card_type' => 'x', 'last_four' => 1, 'created_at' => now(), 'updated_at' => now()])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('order_details')->insert(['contract_id' => $this->w['contract']->id, 'order_id' => $order->id, 'contract_version_id' => $this->w['version']->id, 'created_at' => now(), 'updated_at' => now()])))->toBeTrue();
    });

    it('can not pin, order for or deliver to anything of theirs', function () {
        stockCart($this->person, $this->w['tops'], 1);
        $before = checkoutData();

        expect(fn () => app(ContractVersions::class)->pinOrder($this->theirOrder->order_id, []))->toThrow(ContractRulesRefused::class)
            ->and(fn () => app(Checkout::class)->place($this->theirs['eastUser']->id, ($this->branch)(), [], ($this->key)()))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(Checkout::class)->place($this->person->id, 'branch:'.$this->theirs['east']->id, [], ($this->key)()))->toThrow(ContractRulesRefused::class)
            ->and(checkoutData())->toBe($before);
    });
});

describe('GST', function () {
    it('writes the real rate in the tax breakdown', function () {
        stockCart($this->person, $this->w['tops'], 2);
        $order = ($this->place)();

        expect(Order::query()->sole()->tax_breakdown[0])->toMatchArray(['description' => 'GST', 'percentage' => 10, 'value' => 200, 'currency_code' => 'AUD'])
            ->and(OrderLine::query()->sole()->tax_breakdown[0]['percentage'])->toEqual(10)
            ->and($order->gst_total_cents)->toBe(200);
    });

    it('refuses an item when the store has no default tax zone', function () {
        stockCart($this->person, $this->w['tops'], 1);
        TaxZone::query()->update(['default' => false]);
        $before = checkoutData();

        expect(fn () => ($this->place)())->toThrow(CartRefused::class, 'unavailable items')->and(checkoutData())->toBe($before);
    });

    it('refuses an item whose tax class has no rate', function () {
        stockCart($this->person, $this->w['tops'], 1);
        TaxRateAmount::query()->delete();
        $before = checkoutData();

        expect(fn () => ($this->place)())->toThrow(CartRefused::class, 'unavailable items')->and(checkoutData())->toBe($before);
    });

    it('allows a tax class the config lists as GST-free, with a 0% breakdown', function () {
        TaxRateAmount::query()->delete();
        BlinkFacade::flush(); // Lunar remembers tax rates for the request
        config(['tax.gst_free_tax_classes' => [TaxClass::query()->where('default', true)->value('name')]]);
        stockCart($this->person, $this->w['tops'], 1);
        $order = ($this->place)();

        expect($order->gst_total_cents)->toBe(0)
            ->and(Order::query()->sole()->tax_breakdown[0]['percentage'])->toEqual(0);
    });
});
