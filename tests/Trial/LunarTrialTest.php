<?php

namespace Tests\Trial;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Lunar\Models\Cart;
use Lunar\Models\Channel;
use Lunar\Models\Country;
use Lunar\Models\Currency;
use Lunar\Models\Customer;
use Lunar\Models\CustomerGroup;
use Lunar\Models\Language;
use Lunar\Models\Order;
use Lunar\Models\ProductVariant;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;
use Tests\TestCase;
use Tests\Trial\Support\LunarCheckout;
use Tests\Trial\Support\PayerSplit;

class LunarTrialTest extends TestCase
{
    private Currency $currency;

    private Channel $channel;

    private TaxClass $taxClass;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('su_portal_lunar', $connection->getDatabaseName());
        $this->assertContains($connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1']);

        $connection->beginTransaction();
        $this->beforeApplicationDestroyed(fn () => $connection->rollBack(0));

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        config([
            'scout.driver' => 'null',
            'lunar.orders.draft_status' => LunarCheckout::AWAITING_APPROVAL,
            'lunar.orders.statuses.awaiting-approval' => ['label' => 'Awaiting approval', 'mailers' => [], 'notifications' => []],
            'lunar.orders.statuses.approved' => ['label' => 'Approved', 'mailers' => [], 'notifications' => []],
            'lunar.orders.statuses.rejected' => ['label' => 'Rejected', 'mailers' => [], 'notifications' => []],
        ]);
        Queue::fake();

        Language::factory()->create(['code' => 'en', 'name' => 'English']);
        $this->currency = Currency::factory()->create(['code' => 'AUD', 'exchange_rate' => 1]);
        $this->channel = Channel::factory()->create();
        $this->taxClass = TaxClass::factory()->create();
        $zone = TaxZone::factory()->create(['zone_type' => 'country', 'price_display' => 'tax_exclusive']);
        TaxRateAmount::factory()->create([
            'tax_class_id' => $this->taxClass->id,
            'tax_rate_id' => TaxRate::factory()->for($zone),
            'percentage' => 0,
        ]);
    }

    public function test_same_variant_has_distinct_prices_and_foreign_carts_are_refused_both_ways(): void
    {
        [$alice, $a, $groupA] = $this->contract();
        [$bob, $b, $groupB] = $this->contract();
        $variant = $this->variant('SHARED', 3000);
        $this->price($variant, 1200, $groupA);
        $this->price($variant, 1900, $groupB);
        $a->add($variant);
        $b->add($variant);

        $checkout = new LunarCheckout;
        $this->assertRefused(AuthorizationException::class, fn () => $checkout->quote($a->id));

        foreach ([[$alice, $a, $b, 1200], [$bob, $b, $a, 1900]] as [$staff, $own, $foreign, $cents]) {
            $this->actingAs($staff);
            $this->assertSame(['SHARED' => $cents], $checkout->quote($own->id));
            $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->quote($foreign->id));
        }

        $unscoped = Cart::factory()->create([
            'user_id' => $bob->id, 'channel_id' => $this->channel->id, 'currency_id' => $this->currency->id,
        ]);
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->quote($unscoped->id));

        $wrongCustomer = Cart::factory()->create([
            'user_id' => $bob->id,
            'customer_id' => $a->customer_id,
            'channel_id' => $this->channel->id,
            'currency_id' => $this->currency->id,
        ]);
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->quote($wrongCustomer->id));
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->submit($wrongCustomer->id));

        $b->customer->customerGroups()->attach($groupA);
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->quote($b->id));
    }

    public function test_checkout_allocates_two_cart_lines_using_server_prices_and_allowance_in_cents(): void
    {
        [$staff, $cart] = $this->contract();
        $cart->add($this->variant('UNIFORM', 2250), 2, ['payer' => 'card', 'price' => 1]);
        $cart->add($this->variant('EXTRA', 1299), 3, ['payer' => 'employer', 'price' => 1]);
        $this->actingAs($staff);
        $checkout = new LunarCheckout;

        $this->assertSame([
            'lines' => [
                'UNIFORM' => ['employer' => 4500, 'card' => 0],
                'EXTRA' => ['employer' => 0, 'card' => 3897],
            ],
            'employer' => 4500,
            'card' => 3897,
        ], $checkout->split($cart->id, ['UNIFORM'], 5000));

        $partial = $checkout->split($cart->id, ['UNIFORM'], 3000);
        $this->assertSame(['employer' => 3000, 'card' => 1500], $partial['lines']['UNIFORM']);
        $this->assertSame(8397, $partial['employer'] + $partial['card']);
        $this->assertSame($cart->recalculate()->total->value, $partial['employer'] + $partial['card']);
    }

    public function test_orders_wait_for_a_contract_approver_before_the_downstream_gate_opens(): void
    {
        [$staff, $approvedCart] = $this->contract();
        [, $rejectedCart] = $this->contract();
        $reviewer = User::factory()->create();
        $otherReviewer = User::factory()->create();
        $approvedCart->customer->users()->attach($reviewer);
        $rejectedCart->customer->users()->attach($otherReviewer);
        Gate::define('review-lunar-trial-order', fn (User $user) => in_array(
            $user->id, [$reviewer->id, $otherReviewer->id], true
        ));

        $checkout = new LunarCheckout;
        $orders = [];
        foreach ([$approvedCart, $rejectedCart] as $cart) {
            $this->actingAs($cart->user);
            $cart->add($this->variant('SKU-'.$cart->id, 2250));
            $cart->setBillingAddress([
                'country_id' => Country::factory()->create()->id,
                'first_name' => 'Trial', 'line_one' => '1 Sample Street', 'city' => 'Sydney', 'postcode' => '2000',
            ]);
            $order = $checkout->submit($cart->id);
            $this->assertSame('awaiting-approval', $order->status);
            $this->assertSame('Awaiting approval', $order->status_label);
            $this->assertFalse($checkout->canProceed($order->id));
            $this->assertUnpaidDraft($order);
            $this->assertSame($order->id, $checkout->submit($cart->id)->id);
            $this->assertRefused(AuthorizationException::class, fn () => $checkout->review($order->id, true));
            $orders[] = $order;
        }

        [$approved, $rejected] = $orders;
        $this->actingAs($reviewer);
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->review($rejected->id, true));
        $this->assertSame('approved', $checkout->review($approved->id, true)->status);
        $this->assertRefused(AuthorizationException::class, fn () => $checkout->review($approved->id, false));

        $this->actingAs($otherReviewer);
        $this->assertRefused(ModelNotFoundException::class, fn () => $checkout->review($approved->id, false));
        $this->assertSame('rejected', $checkout->review($rejected->id, false)->status);
        $this->assertRefused(AuthorizationException::class, fn () => $checkout->review($rejected->id, true));

        $this->actingAs($approvedCart->user);
        $this->assertTrue($checkout->canProceed($approved->id));
        $this->assertSame('approved', $checkout->submit($approvedCart->id)->status);
        $this->actingAs($rejectedCart->user);
        $this->assertFalse($checkout->canProceed($rejected->id));
        $this->assertSame('rejected', $checkout->submit($rejectedCart->id)->status);
        $this->assertUnpaidDraft($approved->refresh());
        $this->assertUnpaidDraft($rejected->refresh());
    }

    public function test_same_contract_rule_runs_with_plain_catalogue_amounts_or_lunar(): void
    {
        [$staff, $cart] = $this->contract();
        $cart->add($this->variant('UNIFORM', 3725));
        $cart->add($this->variant('EXTRA', 1475));
        $this->actingAs($staff);

        $plainCatalogue = ['UNIFORM' => 3725, 'EXTRA' => 1475];
        $split = (new PayerSplit)->allocate($plainCatalogue, ['UNIFORM'], 3000);
        $this->assertSame(3000, $split['employer']);
        $this->assertSame(2200, $split['card']);
        $this->assertSame($split, (new LunarCheckout)->split($cart->id, ['UNIFORM'], 3000));
    }

    private function assertUnpaidDraft(Order $order): void
    {
        $this->assertNull($order->placed_at);
        $this->assertFalse($order->transactions()->exists());
    }

    private function assertRefused(string $exception, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected {$exception}.");
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
        }
    }

    private function contract(): array
    {
        $staff = User::factory()->create();
        $customer = Customer::factory()->create();
        $group = CustomerGroup::factory()->create();
        $customer->users()->attach($staff);
        $customer->customerGroups()->attach($group);

        $cart = Cart::factory()->create([
            'user_id' => $staff->id,
            'customer_id' => $customer->id,
            'channel_id' => $this->channel->id,
            'currency_id' => $this->currency->id,
        ]);

        return [$staff, $cart, $group];
    }

    private function variant(string $sku, int $cents): ProductVariant
    {
        $variant = ProductVariant::factory()->create([
            'sku' => $sku,
            'shippable' => false,
            'stock' => 10,
            'tax_class_id' => $this->taxClass->id,
        ]);
        $variant->product->scheduleCustomerGroup(CustomerGroup::all(), pivotData: [
            'purchasable' => true,
            'visible' => true,
        ]);
        $this->price($variant, $cents);

        return $variant;
    }

    private function price(ProductVariant $variant, int $cents, ?CustomerGroup $group = null): void
    {
        $variant->prices()->create([
            'currency_id' => $this->currency->id,
            'customer_group_id' => $group?->id,
            'min_quantity' => 1,
            'price' => $cents,
        ]);
    }
}
