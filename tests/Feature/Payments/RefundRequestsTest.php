<?php

use App\Enums\RefundStatus;
use App\Exceptions\ContractMismatch;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\RefundRequest;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use App\Payments\RefundRefused;
use App\Payments\RefundRequests;
use App\Payments\RefundSender;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordingAlerts;
use Tests\Support\StubPayableOrders;

beforeEach(function () {
    $this->stripe = fakeStripe();
    $this->orders = new StubPayableOrders;
    $this->alerts = new RecordingAlerts;
    app()->instance(PayableOrders::class, $this->orders);
    app()->instance(PaymentAlerts::class, $this->alerts);
    $this->contract = Contract::factory()->create();
    $this->orders->add(10, $this->contract->id, 5000, intent: 'pi_1', lines: [101 => 3000, 102 => 2000]);
    $this->stripe->intent('pi_1', 5000, 'succeeded');
    $this->ask = fn (int $line, string $cause, int $cents) => inContract($this->contract, fn () => app(RefundRequests::class)->request(10, $line, $cause, $cents));
    $this->send = fn () => app(RefundSender::class)->sendAll();
    $this->reload = fn (RefundRequest $r) => inContract($this->contract, fn () => RefundRequest::find($r->id));
});

describe('creating a request', function () {
    it('stores a pending request for the order’s payment intent', function () {
        $r = ($this->ask)(101, 'cancelled_line', 1000);

        expect($r->status)->toBe(RefundStatus::Pending)->and($r->payment_intent_id)->toBe('pi_1')->and($r->amount_cents)->toBe(1000)
            ->and($r->contract_id)->toBe($this->contract->id);
    });

    it('refuses an amount of zero or less, a bad cause, an unknown line, and an order never charged by card', function () {
        $this->orders->add(11, $this->contract->id, 500, lines: [201 => 500]);

        expect(fn () => ($this->ask)(101, 'c', 0))->toThrow(RefundRefused::class)
            ->and(fn () => ($this->ask)(101, 'Bad Cause!', 100))->toThrow(RefundRefused::class)
            ->and(fn () => ($this->ask)(999, 'c', 100))->toThrow(RefundRefused::class)
            ->and(fn () => inContract($this->contract, fn () => app(RefundRequests::class)->request(11, 201, 'c', 100)))->toThrow(RefundRefused::class);
    });

    it('refuses the same cause twice for a line, but accepts a new cause (a second partial cancellation)', function () {
        ($this->ask)(101, 'cancel_1', 1000);

        expect(fn () => ($this->ask)(101, 'cancel_1', 1000))->toThrow(RefundRefused::class);
        expect(($this->ask)(101, 'cancel_2', 500)->amount_cents)->toBe(500);
    });

    it('keeps the total requested for a line at or below what was paid', function () {
        ($this->ask)(101, 'a', 2000);
        ($this->ask)(101, 'b', 1000);

        expect(fn () => ($this->ask)(101, 'c', 1))->toThrow(RefundRefused::class)
            ->and(fn () => ($this->ask)(102, 'a', 2001))->toThrow(RefundRefused::class);
    });

    it('does not let a failed refund free up its share until staff record the bank transfer', function () {
        $r = ($this->ask)(101, 'a', 3000);
        inContract($this->contract, fn () => $r->forceFill(['status' => RefundStatus::Failed])->save());

        expect(fn () => ($this->ask)(101, 'b', 100))->not->toThrow(RefundRefused::class);
        // the failed 3000 no longer counts, so 3000 more would pass the cap only if the first were forgotten
        expect(fn () => ($this->ask)(101, 'c', 2901))->toThrow(RefundRefused::class);

        inContract($this->contract, fn () => app(RefundRequests::class)->recordAlternativeRefund($r->id, 'BANK-123'));

        // now the failed 3000 counts again: 3000 + 100 already requested = line is full
        expect(fn () => ($this->ask)(101, 'd', 1))->toThrow(RefundRefused::class);
    });

    it('records an alternative refund only on a failed request, once, with a reference', function () {
        $pending = ($this->ask)(101, 'a', 100);
        $failed = ($this->ask)(102, 'a', 100);
        inContract($this->contract, fn () => $failed->forceFill(['status' => RefundStatus::Failed])->save());
        $record = fn (int $id, string $ref) => inContract($this->contract, fn () => app(RefundRequests::class)->recordAlternativeRefund($id, $ref));

        expect(fn () => $record($pending->id, 'X'))->toThrow(RefundRefused::class)
            ->and(fn () => $record($failed->id, '  '))->toThrow(RefundRefused::class);
        $record($failed->id, 'BANK-1');
        expect(fn () => $record($failed->id, 'BANK-2'))->toThrow(RefundRefused::class)
            ->and(($this->reload)($failed)->alternative_refund_reference)->toBe('BANK-1');
    });

    it('is refused by the database for a duplicate (line, cause)', function () {
        ($this->ask)(101, 'a', 100);

        expect(fn () => DB::table('refund_requests')->insert([
            'contract_id' => $this->contract->id, 'order_id' => 10, 'order_line_id' => 101, 'cause' => 'a', 'amount_cents' => 1,
            'status' => 'pending', 'payment_intent_id' => 'pi_1', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('is refused by the database for a zero amount', function () {
        expect(fn () => DB::table('refund_requests')->insert([
            'contract_id' => $this->contract->id, 'order_id' => 10, 'order_line_id' => 1, 'cause' => 'z', 'amount_cents' => 0,
            'status' => 'pending', 'payment_intent_id' => 'pi_1', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('is refused by the database for an unknown status', function () {
        expect(fn () => DB::table('refund_requests')->insert([
            'contract_id' => $this->contract->id, 'order_id' => 10, 'order_line_id' => 1, 'cause' => 'z', 'amount_cents' => 5,
            'status' => 'bogus', 'payment_intent_id' => 'pi_1', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });
});

describe('sending', function () {
    it('sends a pending request once, with the request id as key and in the refund metadata', function () {
        $r = ($this->ask)(101, 'a', 1000);

        ($this->send)();

        $calls = $this->stripe->callsTo('POST', '/v1/refunds');
        $sent = ($this->reload)($r);
        expect($calls)->toHaveCount(1)
            ->and($calls[0]['key'])->toBe("testing-refund-request-{$r->id}")
            ->and($calls[0]['params']['metadata']['refund_request_id'])->toBe((string) $r->id)
            ->and($calls[0]['params']['amount'])->toBe(1000)
            ->and($sent->status)->toBe(RefundStatus::Done)
            ->and($sent->stripe_refund_id)->not->toBeNull();
    });

    it('keeps a refund Stripe has not settled as sent, with its Stripe id', function () {
        $this->stripe->nextRefundStatus = 'pending';
        $r = ($this->ask)(101, 'a', 1000);

        ($this->send)();

        expect(($this->reload)($r)->status)->toBe(RefundStatus::Sent);
    });

    it('never sends twice when the sender runs again', function () {
        ($this->ask)(101, 'a', 1000);

        ($this->send)();
        ($this->send)();
        ($this->send)();

        expect($this->stripe->callsTo('POST', '/v1/refunds'))->toHaveCount(1);
    });

    it('re-reads the request under a row lock, so a stale copy or a racing sender sends nothing', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $sender = app(RefundSender::class);
        $statements = [];
        DB::listen(function ($q) use (&$statements) {
            $statements[] = $q->sql;
        });

        inContract($this->contract, fn () => $sender->send($r->id));
        // a second sender that loaded the id while it was still pending
        $second = inContract($this->contract, fn () => $sender->send($r->id));

        expect($second)->toBeFalse()
            ->and($this->stripe->callsTo('POST', '/v1/refunds'))->toHaveCount(1)
            ->and(collect($statements)->filter(fn ($s) => str_contains($s, 'refund_requests') && str_contains($s, 'for update'))->count())->toBeGreaterThanOrEqual(2);
    });

    it('does not refund again after a crash that happened after Stripe accepted the refund', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->afterRefundCreated = function () {
            $this->stripe->afterRefundCreated = null;
            throw new RuntimeException('PHP died after Stripe answered');
        };

        expect(fn () => ($this->send)())->toThrow(RuntimeException::class);
        expect(($this->reload)($r)->status)->toBe(RefundStatus::Pending);

        ($this->send)();

        // Stripe was asked to refund once; the retry found its refund by our metadata and recorded it.
        expect($this->stripe->callsTo('POST', '/v1/refunds'))->toHaveCount(1)
            ->and($this->stripe->refunds)->toHaveCount(1)
            ->and(($this->reload)($r)->status)->toBe(RefundStatus::Done)
            ->and(($this->reload)($r)->stripe_refund_id)->toBe(array_key_first($this->stripe->refunds));
    });

    it('does not refund again after the crash even when Stripe has forgotten the idempotency key', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->afterRefundCreated = function () {
            $this->stripe->afterRefundCreated = null;
            throw new RuntimeException('crash');
        };
        expect(fn () => ($this->send)())->toThrow(RuntimeException::class);

        $this->travel(30)->hours(); // past Stripe's 24-hour key memory; the request itself gives up at 20 hours
        $reflection = new ReflectionProperty($this->stripe, 'idempotent');
        $reflection->setValue($this->stripe, []);
        DB::table('refund_requests')->where('id', $r->id)->update(['created_at' => now()]);

        ($this->send)();

        expect($this->stripe->refunds)->toHaveCount(1)->and(($this->reload)($r)->status)->toBe(RefundStatus::Done);
    });

    it('keeps the request pending and counts the attempt when Stripe is down, then sends on the next run', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->failTimes['POST /v1/refunds'] = 1;

        ($this->send)();
        $afterFailure = ($this->reload)($r);
        ($this->send)();

        expect($afterFailure->status)->toBe(RefundStatus::Pending)->and($afterFailure->attempts)->toBe(1)->and($afterFailure->failure_reason)->not->toBeNull()
            ->and(($this->reload)($r)->status)->toBe(RefundStatus::Done)
            ->and($this->stripe->refunds)->toHaveCount(1);
    });

    it('fails a request Stripe refuses outright (it can never succeed), and alerts', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->rejectTimes['POST /v1/refunds'] = 1;

        ($this->send)();

        expect(($this->reload)($r)->status)->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed'])
            ->and(($this->reload)($r)->failure_reason)->not->toBeNull();
    });

    it('retries, and never fails the request, when Stripe answers 429 too many requests', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->rateLimitTimes['POST /v1/refunds'] = 1;

        ($this->send)();
        $after = ($this->reload)($r);
        ($this->send)();

        expect($after->status)->toBe(RefundStatus::Pending)->and($this->alerts->kinds)->toBe([])
            ->and(($this->reload)($r)->status)->toBe(RefundStatus::Done);
    });

    it('asks Stripe before giving up: a refund made just before a crash is recorded, not failed, even after 20 hours', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->stripe->afterRefundCreated = function () {
            $this->stripe->afterRefundCreated = null;
            throw new RuntimeException('crash');
        };
        expect(fn () => ($this->send)())->toThrow(RuntimeException::class);
        $this->travel(21)->hours();

        ($this->send)();

        expect(($this->reload)($r)->status)->toBe(RefundStatus::Done)->and($this->stripe->refunds)->toHaveCount(1)->and($this->alerts->kinds)->toBe([]);
    });

    it('does not fail an old request while Stripe cannot be asked (an outage after a crash)', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->travel(21)->hours();
        $this->stripe->failTimes['GET /v1/refunds'] = 1;

        ($this->send)();
        expect(($this->reload)($r)->status)->toBe(RefundStatus::Pending)->and($this->alerts->kinds)->toBe([]);

        ($this->send)(); // Stripe is back and holds no refund: now it gives up
        expect(($this->reload)($r)->status)->toBe(RefundStatus::Failed);
    });

    it('gives up after 20 hours without success: failed, for staff to repay another way', function () {
        $r = ($this->ask)(101, 'a', 1000);
        $this->travel(21)->hours();

        ($this->send)();

        expect(($this->reload)($r)->status)->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed'])
            ->and($this->stripe->callsTo('POST', '/v1/refunds'))->toHaveCount(0);
    });

    it('marks a refund failed when Stripe settles it as failed, and alerts', function () {
        $this->stripe->nextRefundStatus = 'failed';
        $r = ($this->ask)(101, 'a', 1000);

        ($this->send)();

        expect(($this->reload)($r)->status)->toBe(RefundStatus::Failed)->and($this->alerts->kinds)->toBe(['refund_failed']);
    });

    it('sends the requests of every contract, each inside its own contract', function () {
        $other = Contract::factory()->create();
        $this->orders->add(20, $other->id, 900, intent: 'pi_2', lines: [301 => 900]);
        $this->stripe->intent('pi_2', 900, 'succeeded');
        ($this->ask)(101, 'a', 1000);
        inContract($other, fn () => app(RefundRequests::class)->request(20, 301, 'a', 900));

        ($this->send)();

        expect($this->stripe->callsTo('POST', '/v1/refunds'))->toHaveCount(2)
            ->and(collect($this->stripe->refunds)->map(fn ($r) => $r['metadata']['contract_id'])->sort()->values()->all())
            ->toBe(collect([$this->contract->id, $other->id])->map(fn ($i) => (string) $i)->sort()->values()->all());
    });

    it('audits the request when created and each time it changes', function () {
        $r = ($this->ask)(101, 'a', 1000);
        ($this->send)();

        $audits = inContract($this->contract, fn () => Audit::where('auditable_type', (new RefundRequest)->getMorphClass())->where('auditable_id', $r->id)->orderBy('id')->get());

        expect($audits->pluck('event')->all())->toBe(['created', 'updated'])
            ->and($audits[1]->old_values['status'])->toBe('pending')
            ->and($audits[1]->new_values['status'])->toBe('done')
            ->and($audits->pluck('contract_id')->unique()->all())->toBe([$this->contract->id]);
    });
});

describe('two contracts', function () {
    beforeEach(function () {
        $this->other = Contract::factory()->create();
        $this->orders->add(20, $this->other->id, 900, intent: 'pi_2', lines: [301 => 900]);
        $this->theirs = inContract($this->other, fn () => app(RefundRequests::class)->request(20, 301, 'a', 900));
        $this->mine = ($this->ask)(101, 'a', 1000);
    });

    it('cannot find another contract’s refund request by id', function () {
        inContract($this->contract, function () {
            expect(RefundRequest::find($this->theirs->id))->toBeNull()
                ->and(RefundRequest::pluck('id')->all())->toBe([$this->mine->id]);
        });
    });

    it('cannot update or delete another contract’s refund request', function () {
        $foreign = $this->theirs;

        expect(fn () => inContract($this->contract, fn () => $foreign->forceFill(['amount_cents' => 1])->save()))->toThrow(ContractMismatch::class)
            ->and(fn () => inContract($this->contract, fn () => $foreign->fresh()->delete()))->toThrow(ContractMismatch::class);
    });

    it('cannot create a refund request in another contract', function () {
        expect(fn () => inContract($this->contract, fn () => RefundRequest::factory()->create(['contract_id' => $this->other->id])))->toThrow(ContractMismatch::class);
    });

    it('cannot request a refund against another contract’s order or line', function () {
        expect(fn () => inContract($this->contract, fn () => app(RefundRequests::class)->request(20, 301, 'x', 100)))->toThrow(RefundRefused::class)
            ->and(fn () => inContract($this->contract, fn () => app(RefundRequests::class)->request(10, 301, 'x', 100)))->toThrow(RefundRefused::class);
    });

    it('cannot record an alternative refund on another contract’s request', function () {
        inContract($this->other, fn () => $this->theirs->forceFill(['status' => RefundStatus::Failed])->save());

        expect(fn () => inContract($this->contract, fn () => app(RefundRequests::class)->recordAlternativeRefund($this->theirs->id, 'BANK')))->toThrow(ModelNotFoundException::class);
    });

    it('cannot be reconciled by an event that names the wrong contract', function () {
        $this->stripe->intent('pi_2', 900, 'succeeded');
        $refund = ['id' => 're_x', 'object' => 'refund', 'amount' => 900, 'currency' => 'aud', 'status' => 'succeeded', 'payment_intent' => 'pi_2',
            'metadata' => ['refund_request_id' => (string) $this->theirs->id, 'contract_id' => (string) $this->contract->id]];
        [$body, $headers] = signedStripeEvent('refund.updated', $refund);

        $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

        expect(inContract($this->other, fn () => RefundRequest::find($this->theirs->id)->status))->toBe(RefundStatus::Pending);
    });
});
