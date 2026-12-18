<?php

use App\Auth\ClientPermissions;
use App\Enums\OrderPaymentPosition;
use App\Enums\OrderState;
use App\Exceptions\ContractMismatch;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Lunar\Models\Order;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Transaction;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Orders\Checkout;
use App\Orders\CheckoutSessions;
use App\Orders\OrderExits;
use App\Payments\CancelsPaymentIntent;
use App\Payments\Ports\PayableOrders;
use App\Payments\SavedPayableOrders;
use App\Payments\StalePaymentSweep;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\StubOrderLines;

/** @param array<string, mixed> $intent */
function sendStripeEvent(string $type, array $intent, string $id = 'evt_1'): void
{
    [$body, $headers] = signedStripeEvent($type, $intent, $id);
    test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
}

/** @return array<string, mixed> */
function paidIntent(OrderDetail $order, string $intentId, ?int $amount = null): array
{
    $amount ??= $order->card_total_cents;

    return ['id' => $intentId, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $amount, 'currency' => 'aud', 'status' => 'succeeded',
        'metadata' => ['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id]];
}

beforeEach(function () {
    $this->stripe = fakeStripe();
    usePanel('portal');
    $this->w = shopWorld();
    $this->person = $this->w['eastUser'];
    // Three tops (two covered) and a cap: $11.00 + $5.50 by card = $16.50 = 1650 cents.
    $this->mixed = function (): OrderDetail {
        stockCart($this->person, $this->w['tops'], 3);
        stockCart($this->person, $this->w['cap'], 1);

        return app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid());
    };
});

describe('checkout opens the payment', function () {
    it('creates one payment intent for the card total, tied to the order and contract', function () {
        $order = ($this->mixed)();
        $calls = $this->stripe->callsTo('POST', '/v1/payment_intents');

        expect($calls)->toHaveCount(1)
            ->and($calls[0]['params'])->toMatchArray(['amount' => 1650, 'currency' => 'aud'])
            ->and($calls[0]['params']['metadata'])->toBe(['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id])
            ->and($order->payment_intent_id)->not->toBeNull();
    });

    it('creates no intent when the allowance pays for everything', function () {
        stockCart($this->person, $this->w['tops'], 2);
        $order = app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid());

        expect($this->stripe->calls)->toBe([])->and($order->payment_intent_id)->toBeNull();
    });

    it('reuses the intent on a double submit', function () {
        stockCart($this->person, $this->w['tops'], 3);
        $key = (string) Str::uuid();
        app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], $key);
        app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], $key);

        expect($this->stripe->callsTo('POST', '/v1/payment_intents'))->toHaveCount(1);
    });

    it('keeps the order when Stripe is down, and opens the intent later from the confirmation page', function () {
        $this->stripe->failTimes['POST /v1/payment_intents'] = 3;
        $order = ($this->mixed)();

        expect($order->state)->toBe(OrderState::AwaitingPayment)->and($order->payment_intent_id)->toBeNull();

        $this->stripe->failTimes = [];
        config()->set('services.stripe.key', 'pk_test_fake');
        actAs($this->person);
        $page = Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('Pay now')->call('preparePayment');

        expect($order->refresh()->payment_intent_id)->not->toBeNull()
            ->and($page->get('clientSecret'))->not->toBeNull();
    });
});

describe('the card form', function () {
    it('gives the secret to the buyer only, never to the person the order is for', function () {
        config()->set('services.stripe.key', 'pk_test_fake');
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, ClientPermissions::ORDER_FOR_OTHERS]])->save();
        stockCart($this->w['eastAdmin'], $this->w['cap'], 1);
        actAs($this->w['eastAdmin']);
        $order = app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid());

        actAs($this->person);
        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertDontSee('Pay now')->call('preparePayment')->assertSet('clientSecret', null);

        actAs($this->w['eastAdmin']);
        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->assertSee('Pay now')->call('preparePayment')->assertNotSet('clientSecret', null)->assertSee('sf-payment-element', false);
    });

    it('hands the one-time secret to the browser in an event, so the card form can mount', function () {
        config()->set('services.stripe.key', 'pk_test_fake');
        $order = ($this->mixed)();
        actAs($this->person);

        $page = Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id]);
        $effects = \Livewire\invade($page)->lastState->getEffects();
        $assets = \Livewire\invade($page)->lastState->getSnapshot()['memo']['assets'] ?? [];
        $page->call('preparePayment');

        $page->assertDispatched('card-form-ready', secret: $page->get('clientSecret'));
        expect($page->get('clientSecret'))->not->toBeNull()
            ->and(implode('', $effects['scripts'] ?? []))->toContain('card-form-ready')->not->toContain($page->get('clientSecret'))
            ->and($assets)->not->toBeEmpty();
    });

    it('says the payment was received, and opens no new payment, when Stripe already has it', function () {
        config()->set('services.stripe.key', 'pk_test_fake');
        $order = ($this->mixed)();
        $this->stripe->intents[$order->refresh()->payment_intent_id]['status'] = 'succeeded';
        $before = count($this->stripe->callsTo('POST', '/v1/payment_intents'));
        actAs($this->person);

        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->call('preparePayment')
            ->assertSet('clientSecret', null)->assertSee('Payment received, confirming')->assertDontSee('Pay now')->assertNotDispatched('card-form-ready');

        expect($this->stripe->callsTo('POST', '/v1/payment_intents'))->toHaveCount($before);
    });

    it('refuses to open the card form for an order that no longer waits for payment', function () {
        $order = ($this->mixed)();
        DB::table('order_details')->where('order_id', $order->order_id)->update(['state' => 'payment_expired']);
        actAs($this->person);

        Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->call('preparePayment')->assertSet('clientSecret', null);
    });

    it('does not let the browser set the secret', function () {
        $order = ($this->mixed)();
        actAs($this->person);

        expect(fn () => Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])->set('clientSecret', 'forged'))->toThrow('Cannot update locked property');
    });
});

describe('a payment arrives', function () {
    it('moves the order on, records one payment and ignores a repeated event', function () {
        $order = ($this->mixed)();
        $intent = paidIntent($order, $order->payment_intent_id);

        sendStripeEvent('payment_intent.succeeded', $intent, 'evt_1');
        sendStripeEvent('payment_intent.succeeded', $intent, 'evt_2');
        sendStripeEvent('payment_intent.succeeded', $intent, 'evt_1');

        $order->refresh();
        $payment = Transaction::query()->withoutGlobalScopes()->sole();

        expect($order->state)->toBe(OrderState::Approved)->and($order->card_paid_at)->not->toBeNull()
            ->and([$payment->type, $payment->driver, $payment->amount->value, $payment->reference, $payment->contract_id])->toBe(['capture', 'stripe', 1650, $order->payment_intent_id, $order->contract_id]);
    });

    it('refuses a payment for the wrong amount and changes nothing', function () {
        $order = ($this->mixed)();

        sendStripeEvent('payment_intent.succeeded', paidIntent($order, $order->payment_intent_id, 1));

        expect($order->refresh()->state)->toBe(OrderState::AwaitingPayment)->and(Transaction::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('starts approval instead of approving when the contract needs it', function () {
        $this->w = shopWorld(approvals: ['mode' => 'su'], legacy: true);
        $this->person = $this->w['eastUser'];
        $order = ($this->mixed)();

        sendStripeEvent('payment_intent.succeeded', paidIntent($order, $order->payment_intent_id));

        expect($order->refresh()->state)->toBe(OrderState::AwaitingApproval);
    });

    it('refunds a payment that arrives after the order expired, once', function () {
        $order = ($this->mixed)();
        app(OrderExits::class)->expirePayment($order->order_id);
        $intent = paidIntent($order, $order->payment_intent_id);

        sendStripeEvent('payment_intent.succeeded', $intent, 'evt_1');
        sendStripeEvent('payment_intent.succeeded', $intent, 'evt_2');

        $refunds = RefundRequest::query()->withoutGlobalScopes()->get();
        expect($refunds)->toHaveCount(2)->and($refunds->sum('amount_cents'))->toBe(1650)->and($refunds->pluck('cause')->unique()->all())->toBe(['late_payment']);
    });
});

describe('the stale payment sweep', function () {
    it('expires an unpaid order after an hour, releasing the allowance', function () {
        $order = ($this->mixed)();
        DB::table('order_details')->where('order_id', $order->order_id)->update(['submitted_at' => now()->subMinutes(61)]);
        app(ContractContext::class)->clear();

        expect(app(StalePaymentSweep::class)->run())->toBe(1);

        app(ContractContext::class)->set($this->w['contract']);
        expect($order->refresh()->state)->toBe(OrderState::PaymentExpired)->and(balanceOf($this->person, $this->w['group'])->reserved)->toBe(0);
    });

    it('leaves a fresh order alone', function () {
        ($this->mixed)();
        app(ContractContext::class)->clear();

        expect(app(StalePaymentSweep::class)->run())->toBe(0);
    });
});

describe('the payment port', function () {
    it('is the saved orders, and finds an order only inside its own contract', function () {
        $order = ($this->mixed)();
        $port = app(PayableOrders::class);
        $theirs = shopWorld();
        app(ContractContext::class)->set($this->w['contract']);

        DB::transaction(function () use ($port, $order, $theirs): void {
            $found = $port->lockForPayment($this->w['contract']->id, $order->order_id);
            expect($port)->toBeInstanceOf(SavedPayableOrders::class)
                ->and([$found->position, $found->cardTotalCents, $found->contractId])->toBe([OrderPaymentPosition::AwaitingPayment, 1650, $this->w['contract']->id])
                ->and($port->lockForPayment($theirs['contract']->id, $order->order_id))->toBeNull();
        });

        $this->w['contract']->refresh();
        expect(DB::transaction(fn () => $port->lockForPayment($this->w['contract']->id, 999999)))->toBeNull();
    });

    it('maps every state to a payment position', function () {
        $order = ($this->mixed)();
        $port = app(PayableOrders::class);
        $positions = [];

        foreach ([['awaiting_payment', OrderPaymentPosition::AwaitingPayment], ['approved', OrderPaymentPosition::Paid], ['payment_expired', OrderPaymentPosition::Exited], ['cancelled', OrderPaymentPosition::Exited]] as [$state, $expected]) {
            DB::statement('alter table order_details disable trigger order_details_state_moves');
            DB::table('order_details')->where('order_id', $order->order_id)->update(['state' => $state]);
            $positions[$state] = DB::transaction(fn () => $port->lockForPayment($this->w['contract']->id, $order->order_id)->position) === $expected;
        }

        expect($positions)->each->toBeTrue();
    });
});

describe('database guards for payments', function () {
    it('keeps refunds at or below what the line was paid, even with a direct write', function () {
        $order = ($this->mixed)();
        sendStripeEvent('payment_intent.succeeded', paidIntent($order, $order->payment_intent_id));
        $line = OrderLine::query()->where('order_id', $order->order_id)->where('payer', 'employee')->orderBy('id')->firstOrFail();
        $row = fn (int $cents, string $cause): array => ['contract_id' => $order->contract_id, 'order_id' => $order->order_id, 'order_line_id' => $line->id, 'cause' => $cause, 'amount_cents' => $cents, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];

        DB::table('refund_requests')->insert($row($line->total - 100, 'one'));

        expect(dbRefuses(fn () => DB::table('refund_requests')->insert($row(101, 'two'))))->toBeTrue()
            ->and(DB::table('refund_requests')->insert($row(100, 'three')))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('refund_requests')->where('cause', 'three')->update(['amount_cents' => 101])))->toBeTrue();
    });

    it('counts a failed refund again only once repaid another way', function () {
        $order = ($this->mixed)();
        sendStripeEvent('payment_intent.succeeded', paidIntent($order, $order->payment_intent_id));
        $line = OrderLine::query()->where('order_id', $order->order_id)->where('payer', 'employee')->orderBy('id')->firstOrFail();
        $row = fn (string $cause, string $status): array => ['contract_id' => $order->contract_id, 'order_id' => $order->order_id, 'order_line_id' => $line->id, 'cause' => $cause, 'amount_cents' => $line->total, 'status' => $status, 'created_at' => now(), 'updated_at' => now()];

        DB::table('refund_requests')->insert($row('a', 'failed'));
        DB::table('refund_requests')->insert($row('b', 'pending'));

        expect(dbRefuses(fn () => DB::table('refund_requests')->where('cause', 'a')->update(['alternative_refund_recorded_at' => now(), 'alternative_refund_reference' => 'BANK-1'])))->toBeTrue();
    });

    it('ties a refund to an order and a line of the same contract', function () {
        $order = ($this->mixed)();
        $theirs = shopWorld();
        app(ContractContext::class)->set($this->w['contract']);
        $line = OrderLine::query()->where('order_id', $order->order_id)->firstOrFail();
        $base = ['order_id' => $order->order_id, 'order_line_id' => $line->id, 'cause' => 'x', 'amount_cents' => 1, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];

        expect(dbRefuses(fn () => DB::table('refund_requests')->insert([...$base, 'contract_id' => $theirs['contract']->id])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('refund_requests')->insert([...$base, 'contract_id' => $order->contract_id, 'order_line_id' => 999999])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('refund_requests')->insert([...$base, 'contract_id' => $order->contract_id, 'order_id' => 999999])))->toBeTrue();
    });

    it('records a payment once per intent and never changes or deletes it', function () {
        $order = ($this->mixed)();
        sendStripeEvent('payment_intent.succeeded', paidIntent($order, $order->payment_intent_id));
        $payment = Transaction::query()->sole();
        $copy = (array) DB::table('lunar_transactions')->first();
        unset($copy['id']);

        expect(dbRefuses(fn () => DB::table('lunar_transactions')->insert($copy)))->toBeTrue()
            ->and(fn () => $payment->forceFill(['amount' => 1])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => $payment->delete())->toThrow(LogicException::class)
            ->and(Order::query()->count())->toBe(1);
    });

    it('stores an intent id on one order only', function () {
        $order = ($this->mixed)();
        $other = DB::table('order_details')->where('order_id', '<>', $order->order_id)->first();

        expect($other)->toBeNull();
        expect(dbRefuses(fn () => DB::table('order_details')->insert([
            'contract_id' => $order->contract_id, 'order_id' => StubOrderLines::order($order->contract_id), 'contract_version_id' => $order->contract_version_id,
            'payment_intent_id' => $order->payment_intent_id, 'created_at' => now(), 'updated_at' => now(),
        ])))->toBeTrue();
    });
});

describe('cancelling an order', function () {
    beforeEach(function () {
        actAs($this->person);
        $this->order = ($this->mixed)();
        $this->intentId = $this->order->refresh()->payment_intent_id;
    });

    it('cancels the open payment intent once, with a stable key', function () {
        app(CheckoutSessions::class)->expire($this->order->order_id);
        app(CheckoutSessions::class)->expire($this->order->order_id);

        $cancels = $this->stripe->callsTo('POST', "/v1/payment_intents/{$this->intentId}/cancel");
        expect($this->stripe->intents[$this->intentId]['status'])->toBe('canceled')
            ->and($cancels)->toHaveCount(1)->and($cancels[0]['key'])->toEndWith("cancel-{$this->intentId}");
    });

    it('never cancels an intent that has already succeeded', function () {
        $this->stripe->intents[$this->intentId]['status'] = 'succeeded';

        app(CheckoutSessions::class)->expire($this->order->order_id);

        expect($this->stripe->callsTo('POST', "/v1/payment_intents/{$this->intentId}/cancel"))->toBe([])
            ->and($this->stripe->intents[$this->intentId]['status'])->toBe('succeeded');
    });

    it('is wired to the order exits', function () {
        expect(app(CheckoutSessions::class))->toBeInstanceOf(CancelsPaymentIntent::class);
    });
});
