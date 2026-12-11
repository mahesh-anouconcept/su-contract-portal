<?php

use App\Enums\OrderPaymentPosition;
use App\Models\Contract;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use App\Payments\StalePaymentSweep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Support\RecordingAlerts;
use Tests\Support\StubPayableOrders;

beforeEach(function () {
    $this->stripe = fakeStripe();
    $this->orders = new StubPayableOrders;
    $this->alerts = new RecordingAlerts;
    app()->instance(PayableOrders::class, $this->orders);
    app()->instance(PaymentAlerts::class, $this->alerts);
    $this->contract = Contract::factory()->create();
    $this->old = CarbonImmutable::now()->subMinutes(61);
    $this->metadata = fn (int $order) => ['order_id' => (string) $order, 'contract_id' => (string) $this->contract->id];
});

it('cancels the intent of an unpaid order older than 60 minutes and expires the order', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method', ($this->metadata)(10));

    $handled = app(StalePaymentSweep::class)->run();

    expect($handled)->toBe(1)
        ->and($this->stripe->intents['pi_1']['status'])->toBe('canceled')
        ->and($this->stripe->callsTo('POST', '/v1/payment_intents/pi_1/cancel'))->toHaveCount(1)
        ->and($this->orders->log)->toBe(['expired:10'])
        ->and($this->orders->position(10))->toBe(OrderPaymentPosition::Exited);
});

it('leaves an order that is younger than 60 minutes alone', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: CarbonImmutable::now()->subMinutes(59));
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method');

    expect(app(StalePaymentSweep::class)->run())->toBe(0)->and($this->stripe->calls)->toBe([]);
});

it('confirms an order whose payment Stripe has but whose webhook was missed', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'succeeded', ($this->metadata)(10));

    app(StalePaymentSweep::class)->run();

    expect($this->orders->log)->toBe(['paid:10:5000'])->and($this->stripe->callsTo('POST', '/v1/payment_intents/pi_1/cancel'))->toHaveCount(0);
});

it('treats Stripe’s processing status as not expired yet', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'processing');

    expect(app(StalePaymentSweep::class)->run())->toBe(0)
        ->and($this->orders->log)->toBe([])
        ->and($this->stripe->callsTo('POST', '/v1/payment_intents/pi_1/cancel'))->toHaveCount(0);
});

it('expires an order whose intent was already cancelled, and one that never got an intent', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->orders->add(11, $this->contract->id, 5000, since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'canceled');

    app(StalePaymentSweep::class)->run();

    expect($this->orders->log)->toBe(['expired:10', 'expired:11']);
});

it('refunds, rather than confirms, a success webhook that arrives after the sweep expired the order', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old, lines: [101 => 5000]);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method', ($this->metadata)(10));
    app(StalePaymentSweep::class)->run();

    // the person paid in the instant before the cancel: the late event now finds an exited order and the order module is asked to refund
    [$body, $headers] = signedStripeEvent('payment_intent.succeeded', ['id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'aud', 'status' => 'succeeded', 'metadata' => ($this->metadata)(10)]);
    $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

    expect($this->orders->log)->toBe(['expired:10', 'late_refund:10']);
});

it('carries on with the other orders when Stripe fails for one, and alerts', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->orders->add(11, $this->contract->id, 5000, intent: 'pi_2', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method');
    $this->stripe->intent('pi_2', 5000, 'requires_payment_method');
    $this->stripe->failTimes['GET /v1/payment_intents/pi_1'] = 1;

    app(StalePaymentSweep::class)->run();

    expect($this->orders->position(11))->toBe(OrderPaymentPosition::Exited)
        ->and($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)
        ->and($this->alerts->kinds)->toBe(['sweep_stripe_error']);
});

it('skips an order whose payment number Stripe does not know, and alerts once a day for it', function () {
    Log::spy();
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_unknown', since: $this->old);
    $this->orders->add(11, $this->contract->id, 5000, intent: 'pi_2', since: $this->old);
    $this->stripe->intent('pi_2', 5000, 'requires_payment_method');

    app(StalePaymentSweep::class)->run();
    app(StalePaymentSweep::class)->run();

    expect($this->orders->position(11))->toBe(OrderPaymentPosition::Exited)
        ->and($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)
        ->and($this->alerts->kinds)->toBe(['sweep_unknown_payment_intent'])
        ->and($this->alerts->contexts[0])->toMatchArray(['order_id' => 10, 'contract_id' => $this->contract->id]);
    Log::shouldHaveReceived('warning')->once();
});

it('still raises sweep_stripe_error for a Stripe 400 that is not resource_missing', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method');
    $this->stripe->badParameterTimes['GET /v1/payment_intents/pi_1'] = 1;

    app(StalePaymentSweep::class)->run();

    expect($this->alerts->kinds)->toBe(['sweep_stripe_error'])
        ->and($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
});

it('alerts a payment amount mismatch once, not every minute', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 4000, 'succeeded', ($this->metadata)(10));

    app(StalePaymentSweep::class)->run();
    app(StalePaymentSweep::class)->run();
    app(StalePaymentSweep::class)->run();

    expect($this->alerts->kinds)->toBe(['payment_amount_mismatch'])->and($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
});

it('uses idempotency keys that start with the app environment', function () {
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method');

    app(StalePaymentSweep::class)->run();

    expect($this->stripe->callsTo('POST', '/v1/payment_intents/pi_1/cancel')[0]['key'])->toBe('testing-sweep-cancel-pi_1');
});

it('sweeps orders of every contract inside their own contract', function () {
    $other = Contract::factory()->create();
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', since: $this->old);
    $this->orders->add(20, $other->id, 900, intent: 'pi_2', since: $this->old);
    $this->stripe->intent('pi_1', 5000, 'requires_payment_method');
    $this->stripe->intent('pi_2', 900, 'requires_payment_method');

    expect(app(StalePaymentSweep::class)->run())->toBe(2);
});

it('is scheduled every minute from cron, with the refund sender', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('payments:sweep')->assertSuccessful();
    $this->artisan('schedule:list')->expectsOutputToContain('payments:send-refunds')->assertSuccessful();
});
