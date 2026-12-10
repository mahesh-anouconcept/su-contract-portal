<?php

use App\Enums\OrderPaymentPosition;
use App\Models\Contract;
use App\Payments\PaymentIntentService;
use App\Payments\Ports\PayableOrders;
use Tests\Support\StubPayableOrders;

beforeEach(function () {
    $this->stripe = fakeStripe();
    $this->orders = new StubPayableOrders;
    app()->instance(PayableOrders::class, $this->orders);
    $this->contract = Contract::factory()->create();
    $this->orders->add(10, $this->contract->id, 4750);
});

it('creates the intent for the server’s card total in AUD cents, with the order in its metadata', function () {
    $details = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));

    $call = $this->stripe->callsTo('POST', '/v1/payment_intents')[0];
    expect($details->amountCents)->toBe(4750)
        ->and($details->clientSecret)->not->toBe('')
        ->and($call['params']['amount'])->toBe(4750)
        ->and($call['params']['currency'])->toBe('aud')
        ->and($call['params']['metadata'])->toBe(['order_id' => '10', 'contract_id' => (string) $this->contract->id])
        ->and($call['key'])->toStartWith('testing-order-')
        ->and($this->orders->orders[10]['intent'])->toBe($details->id);
});

it('takes no amount from the caller: the only input is the order id', function () {
    $parameters = (new ReflectionMethod(PaymentIntentService::class, 'forOrder'))->getParameters();

    expect(array_map(fn ($p) => $p->getName(), $parameters))->toBe(['orderId']);
});

it('reuses the same intent on a second call instead of creating another', function () {
    $first = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));
    $second = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));

    expect($second->id)->toBe($first->id)->and($this->stripe->callsTo('POST', '/v1/payment_intents'))->toHaveCount(1);
});

it('updates the amount of an unpaid intent when the server total changed', function () {
    $first = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));
    $this->orders->orders[10]['total'] = 3000;

    $second = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));

    expect($second->id)->toBe($first->id)->and($second->amountCents)->toBe(3000)->and($this->stripe->intents[$first->id]['amount'])->toBe(3000);
});

it('uses an idempotency key, so a repeated create after a crash is the same intent at Stripe', function () {
    inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));
    $this->orders->orders[10]['intent'] = null; // the crash: Stripe made it, we never saved the id

    $again = inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10));

    expect(array_keys($this->stripe->intents))->toHaveCount(1)->and($again->id)->toBe(array_key_first($this->stripe->intents));
});

it('refuses an order that is not awaiting payment, has nothing to charge, or is in another contract', function () {
    $this->orders->add(11, $this->contract->id, 1000, OrderPaymentPosition::Paid);
    $this->orders->add(12, $this->contract->id, 0);
    $this->orders->add(13, Contract::factory()->create()->id, 1000);

    foreach ([11, 12, 13] as $id) {
        expect(fn () => inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder($id)))->toThrow(LogicException::class);
    }

    expect($this->stripe->calls)->toBe([]);
});

it('refuses to reuse an intent that already succeeded or was cancelled', function () {
    $this->stripe->intent('pi_done', 4750, 'succeeded');
    $this->orders->orders[10]['intent'] = 'pi_done';

    expect(fn () => inContract($this->contract, fn () => app(PaymentIntentService::class)->forOrder(10)))->toThrow(LogicException::class);
});
