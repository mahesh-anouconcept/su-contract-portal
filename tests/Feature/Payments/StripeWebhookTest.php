<?php

use App\Enums\OrderPaymentPosition;
use App\Enums\RefundStatus;
use App\Models\Contract;
use App\Models\RefundRequest;
use App\Models\StripeEvent;
use App\Payments\Data\PayableOrder;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RecordingAlerts;
use Tests\Support\StubPayableOrders;

/** @param array{0: string, 1: array<string, string>} $event */
function postStripeWebhook(array $event): TestResponse
{
    [$body, $headers] = $event;

    return test()->call('POST', '/stripe/webhook', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'] ?? '',
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

/** @return array<string, mixed> */
function succeededIntent(Contract $contract, int $orderId, int $amount = 5000, string $id = 'pi_1'): array
{
    return [
        'id' => $id, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $amount, 'currency' => 'aud',
        'status' => 'succeeded', 'metadata' => ['order_id' => (string) $orderId, 'contract_id' => (string) $contract->id],
    ];
}

beforeEach(function () {
    $this->stripe = fakeStripe();
    $this->orders = new StubPayableOrders;
    $this->alerts = new RecordingAlerts;
    app()->instance(PayableOrders::class, $this->orders);
    app()->instance(PaymentAlerts::class, $this->alerts);
    $this->contract = Contract::factory()->create();
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', lines: [101 => 3000, 102 => 2000]);
});

describe('signature', function () {
    it('refuses an event with no signature', function () {
        $event = signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10));
        $event[1]['Stripe-Signature'] = '';

        postStripeWebhook($event)->assertStatus(400);

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)
            ->and(StripeEvent::count())->toBe(0);
    });

    it('refuses an event signed with the wrong secret', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), secret: 'whsec_other'))->assertStatus(400);

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
    });

    it('refuses a body changed after signing', function () {
        [$body, $headers] = signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10));

        postStripeWebhook([str_replace('5000', '1', $body), $headers])->assertStatus(400);

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
    });

    it('refuses a correctly signed but old event (replay)', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), timestamp: time() - 3600))->assertStatus(400);

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
    });

    it('answers 500, not 200, when the server has no webhook secret', function () {
        config()->set('services.stripe.webhook_secret', '');

        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10)))->assertStatus(500);
    });

    it('needs no CSRF token (the signature is the credential)', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10)))->assertOk();
    });
});

describe('payment events', function () {
    it('confirms a payment once and records the event', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10)))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::Paid)
            ->and($this->orders->log)->toBe(['paid:10:5000'])
            ->and(StripeEvent::where('stripe_event_id', 'evt_test_1')->value('outcome'))->toBe('processed:paid');
    });

    it('changes nothing when the same event is delivered again', function () {
        $event = signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10));

        postStripeWebhook($event)->assertOk();
        postStripeWebhook($event)->assertOk();

        expect($this->orders->log)->toBe(['paid:10:5000'])->and(StripeEvent::count())->toBe(1);
    });

    it('changes nothing for a different event about an order already paid (the sweep got there first)', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), 'evt_b'))->assertOk();

        expect($this->orders->log)->toBe(['paid:10:5000'])
            ->and(StripeEvent::where('stripe_event_id', 'evt_b')->value('outcome'))->toBe('ignored:already_paid')
            ->and(inContract($this->contract, fn () => RefundRequest::count()))->toBe(0);
    });

    it('refuses to confirm when the amount does not match the server total, and alerts', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10, amount: 4999)))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)
            ->and($this->alerts->kinds)->toBe(['payment_amount_mismatch']);
    });

    it('refuses to confirm a payment in another currency', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', [...succeededIntent($this->contract, 10), 'currency' => 'usd']))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);
    });

    it('ignores an intent that is not the order’s own intent, and alerts', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10, id: 'pi_other')))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)
            ->and($this->alerts->kinds)->toBe(['payment_intent_mismatch']);
    });

    it('ignores an event for an unknown order or an unknown contract', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 999), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', [...succeededIntent($this->contract, 10), 'metadata' => ['order_id' => '10', 'contract_id' => '99999']], 'evt_b'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', [...succeededIntent($this->contract, 10), 'metadata' => []], 'evt_c'))->assertOk();

        expect($this->orders->log)->toBe([])
            ->and(StripeEvent::orderBy('id')->pluck('outcome')->all())->toBe(['ignored:unknown_order', 'ignored:unknown_contract', 'ignored:no_order_reference']);
    });

    it('keeps the order awaiting payment after a failed or cancelled payment', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.payment_failed', succeededIntent($this->contract, 10), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.canceled', succeededIntent($this->contract, 10), 'evt_b'))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment)->and($this->orders->log)->toBe([]);
    });

    it('does not let a failure event undo an order that was then paid (out of order)', function () {
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.payment_failed', succeededIntent($this->contract, 10), 'evt_b'))->assertOk();

        expect($this->orders->position(10))->toBe(OrderPaymentPosition::Paid);
    });

    it('requests a refund of every card line when payment arrives after a side exit', function () {
        $this->orders->orders[10]['position'] = OrderPaymentPosition::Exited;

        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10)))->assertOk();

        $requests = inContract($this->contract, fn () => RefundRequest::orderBy('order_line_id')->get());
        expect($requests->pluck('amount_cents')->all())->toBe([3000, 2000])
            ->and($requests->pluck('cause')->unique()->all())->toBe(['late_payment'])
            ->and($requests->pluck('status')->unique()->all())->toBe([RefundStatus::Pending])
            ->and($this->orders->log)->toBe([]);
    });

    it('requests the late-payment refunds only once, even for a second event', function () {
        $this->orders->orders[10]['position'] = OrderPaymentPosition::Exited;

        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10), 'evt_b'))->assertOk();

        expect(inContract($this->contract, fn () => RefundRequest::count()))->toBe(2);
    });

    it('rolls everything back and answers 5xx when processing fails, so Stripe retries', function () {
        $orders = new class extends StubPayableOrders
        {
            public function markPaid(PayableOrder $order, string $intentId, int $amountCents): void
            {
                throw new RuntimeException('database down');
            }
        };
        $orders->orders = $this->orders->orders;
        app()->instance(PayableOrders::class, $orders);

        $event = signedStripeEvent('payment_intent.succeeded', succeededIntent($this->contract, 10));
        $this->withoutExceptionHandling();
        expect(fn () => postStripeWebhook($event))->toThrow(RuntimeException::class);

        expect(StripeEvent::count())->toBe(0);
    });
});

describe('refund events', function () {
    beforeEach(function () {
        $this->request = inContract($this->contract, function () {
            $r = RefundRequest::factory()->sent('re_1')->create(['order_id' => 10, 'order_line_id' => 101, 'amount_cents' => 3000, 'payment_intent_id' => 'pi_1']);

            return $r;
        });
        $this->refundObject = fn (string $status = 'succeeded', array $overrides = []) => [
            'id' => 're_1', 'object' => 'refund', 'amount' => 3000, 'currency' => 'aud', 'status' => $status, 'payment_intent' => 'pi_1',
            'metadata' => ['refund_request_id' => (string) $this->request->id, 'contract_id' => (string) $this->contract->id],
            ...$overrides,
        ];
        $this->status = fn () => inContract($this->contract, fn () => RefundRequest::find($this->request->id)->status);
    });

    it('marks a sent refund done when Stripe says it succeeded', function () {
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)()))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Done);
    });

    it('handles a refund that fails after it was sent: failed, with an alert', function () {
        postStripeWebhook(signedStripeEvent('refund.failed', ($this->refundObject)('failed')))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed']);
    });

    it('moves a refund that fails after it succeeded from done to failed, and alerts', function () {
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)(), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('refund.failed', ($this->refundObject)('failed'), 'evt_b'))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed']);
    });

    it('leaves a done refund alone when Stripe repeats that it succeeded', function () {
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)(), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)(), 'evt_b'))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Done)->and($this->alerts->kinds)->toBe([]);
    });

    it('alerts a conflict, and changes nothing, when a failed request meets a succeeded Stripe refund', function () {
        postStripeWebhook(signedStripeEvent('refund.failed', ($this->refundObject)('failed'), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)('succeeded'), 'evt_b'))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed', 'refund_conflict']);
    });

    it('does not alert again when a failed request meets another failed event', function () {
        postStripeWebhook(signedStripeEvent('refund.failed', ($this->refundObject)('failed'), 'evt_a'))->assertOk();
        postStripeWebhook(signedStripeEvent('refund.failed', ($this->refundObject)('failed'), 'evt_b'))->assertOk();

        expect($this->alerts->kinds)->toBe(['refund_failed']);
    });

    it('ignores a refund event whose amount or intent does not match the request, and alerts', function () {
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)('succeeded', ['amount' => 1])))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Sent)->and($this->alerts->kinds)->toBe(['refund_mismatch']);
    });

    it('ignores a refund event that arrives before the refund is settled', function () {
        postStripeWebhook(signedStripeEvent('refund.updated', ($this->refundObject)('pending')))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Sent);
    });

    it('reconciles charge.refunded from the refunds Stripe lists, matched by metadata', function () {
        $this->stripe->intent('pi_1', 5000, 'succeeded', ['order_id' => '10', 'contract_id' => (string) $this->contract->id]);
        $this->stripe->refunds['re_1'] = ($this->refundObject)();

        postStripeWebhook(signedStripeEvent('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Done);
    });

    it('alerts staff about a refund made in the Stripe dashboard (no request id)', function () {
        $this->stripe->intent('pi_1', 5000, 'succeeded', ['order_id' => '10', 'contract_id' => (string) $this->contract->id]);
        $this->stripe->refunds['re_x'] = ['id' => 're_x', 'object' => 'refund', 'amount' => 100, 'currency' => 'aud', 'status' => 'succeeded', 'payment_intent' => 'pi_1', 'metadata' => []];

        postStripeWebhook(signedStripeEvent('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']))->assertOk();

        expect($this->alerts->kinds)->toBe(['refund_without_request']);
    });

    it('ignores a charge.refunded that arrives before anything was refunded (out of order)', function () {
        $this->stripe->intent('pi_1', 5000, 'succeeded', ['order_id' => '10', 'contract_id' => (string) $this->contract->id]);

        postStripeWebhook(signedStripeEvent('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']))->assertOk();

        expect(($this->status)())->toBe(RefundStatus::Sent)->and($this->orders->log)->toBe([]);
    });
});

it('ignores event types it does not handle', function () {
    postStripeWebhook(signedStripeEvent('customer.created', ['id' => 'cus_1', 'object' => 'customer']))->assertOk();

    expect(StripeEvent::first()->outcome)->toBe('ignored:type');
});

it('lets the model write an event outcome once, from received only', function () {
    DB::table('stripe_events')->insert(['stripe_event_id' => 'evt_r', 'type' => 't', 'outcome' => 'received', 'created_at' => now(), 'updated_at' => now()]);

    StripeEvent::where('stripe_event_id', 'evt_r')->first()->update(['outcome' => 'processed:paid']);

    expect(StripeEvent::where('stripe_event_id', 'evt_r')->value('outcome'))->toBe('processed:paid')
        ->and(fn () => StripeEvent::where('stripe_event_id', 'evt_r')->first()->update(['outcome' => 'again']))->toThrow(LogicException::class);
});

it('refuses, in the database, to change a settled event row', function () {
    DB::table('stripe_events')->insert(['stripe_event_id' => 'evt_s', 'type' => 't', 'outcome' => 'processed:paid', 'created_at' => now(), 'updated_at' => now()]);

    DB::table('stripe_events')->where('stripe_event_id', 'evt_s')->update(['outcome' => 'x']);
})->throws(QueryException::class);

it('refuses, in the database, to change anything but the outcome of a received row', function () {
    DB::table('stripe_events')->insert(['stripe_event_id' => 'evt_t', 'type' => 't', 'outcome' => 'received', 'created_at' => now(), 'updated_at' => now()]);

    DB::table('stripe_events')->where('stripe_event_id', 'evt_t')->update(['type' => 'other', 'outcome' => 'x']);
})->throws(QueryException::class);

it('refuses, in the database, to delete an event row', function () {
    DB::table('stripe_events')->insert(['stripe_event_id' => 'evt_d', 'type' => 't', 'outcome' => 'received', 'created_at' => now(), 'updated_at' => now()]);

    DB::table('stripe_events')->where('stripe_event_id', 'evt_d')->delete();
})->throws(QueryException::class);

it('never changes or deletes an event ledger row', function () {
    postStripeWebhook(signedStripeEvent('customer.created', ['id' => 'cus_1', 'object' => 'customer']))->assertOk();

    expect(fn () => StripeEvent::first()->update(['outcome' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => StripeEvent::first()->delete())->toThrow(LogicException::class);
});

it('has no route that Lunar’s Stripe add-on would have registered', function () {
    expect(collect(app('router')->getRoutes()->getRoutes())->map->uri()->filter(fn ($u) => str_contains($u, 'stripe'))->values()->all())->toBe(['stripe/webhook']);
});
