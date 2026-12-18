<?php

use App\Emails\ContractEmails;
use App\Enums\EmailType;
use App\Enums\Payer;
use App\Lunar\Cart\CartRefused;
use App\Models\Membership;
use App\Models\RefundRequest;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use App\Orders\OrderRefused;
use App\Orders\OrderSubmission;
use App\Payments\RefundReconciler;
use App\Payments\RefundSender;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSessions;

/*
 * The order emails (Task F1). These run the REAL queue: nothing is faked. A job is written to the
 * database queue after the commit, a worker runs it, and the array mailer catches the message.
 */

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    fakeBreachCheck();
});

/** Runs every queued job, then returns (and forgets) the messages delivered since the last call as "address | subject" strings. @return list<string> */
function drainOrderEmails(): array
{
    test()->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(0);
    // The worker clears the contract context when a job ends, as it must. The test goes on in its own contract.
    app(ContractContext::class)->set(test()->w['contract']);

    $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $delivered = array_map(
        fn ($message): string => $message->getOriginalMessage()->getTo()[0]->getAddress().' | '.$message->getOriginalMessage()->getSubject(),
        $transport->messages()->all(),
    );
    $transport->flush();

    return $delivered;
}

function emailOf(Membership $person): string
{
    return (string) User::query()->findOrFail($person->user_id)->email;
}

function switchOff(EmailType $type): void
{
    app(ContractEmails::class)->set(test()->w['contract'], $type, false, staffWith(['View:ContractEmailsPage']));
}

/** An order of one card-paid line, submitted by the east user (it waits for payment). */
function cardOrder(): int
{
    $w = test()->w;

    return submitOrder($w['eastUser'], $w['eastUser'], [plannedLine($w['product'], 1, Payer::Employee)]);
}

/** An order of one allowance-funded top, submitted by the east user. */
function fundedOrder(): int
{
    $w = test()->w;

    return submitOrder($w['eastUser'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
}

describe('order confirmation', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'none']);
    });

    it('is queued when the order is placed and goes to the buyer only, with an audit entry', function () {
        $id = fundedOrder();

        expect(DB::table('jobs')->count())->toBe(1)
            ->and(drainOrderEmails())->toBe([emailOf($this->w['eastUser'])." | Order #{$id} received"])
            ->and(DB::table('audits')->where('event', 'email_sent')->where('contract_id', $this->w['contract']->id)->count())->toBe(1);
    });

    it('is not sent when the contract has switched it off', function () {
        switchOff(EmailType::OrderConfirmation);
        fundedOrder();

        expect(drainOrderEmails())->toBe([]);
    });

    it('is not sent when the order is rolled back', function () {
        try {
            DB::transaction(function () {
                fundedOrder();

                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        expect(DB::table('jobs')->count())->toBe(0)->and(drainOrderEmails())->toBe([]);
    });

    it('is not sent a second time when the same order is submitted again', function () {
        $id = fundedOrder();

        expect(fn () => app(OrderSubmission::class)->submit($id, $this->w['eastUser']))->toThrow(OrderRefused::class)
            ->and(DB::table('jobs')->count())->toBe(1);
    });

    it('sends another contract’s people nothing', function () {
        $other = clientWorld();
        $this->w = orderWorld(approvals: ['mode' => 'none']);
        fundedOrder();
        $messages = drainOrderEmails();

        expect($messages)->toHaveCount(1)
            ->and($messages[0])->not->toContain(emailOf($other['owner']))->not->toContain(emailOf($other['eastUser']));
    });
});

describe('approval request', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    });

    it('goes to the active approvers who may decide, and to nobody else', function () {
        $pending = approverIn($this->w['east']);
        User::query()->findOrFail($pending->user_id)->forceFill(['activated_at' => null])->save();
        $id = fundedOrder();

        $sent = collect(drainOrderEmails())->filter(fn (string $line): bool => str_contains($line, 'Approval needed'))->sort()->values()->all();
        // Only the main admin decides the client step, so only the main admin is asked.
        $expected = collect([$this->w['owner']])->map(fn (Membership $m): string => emailOf($m)." | Approval needed: order #{$id}")->sort()->values()->all();

        expect($sent)->toBe($expected)
            ->and(implode(' ', $sent))->not->toContain(emailOf($pending))
            ->not->toContain(emailOf($this->w['westAdmin']))
            ->not->toContain(emailOf($this->w['eastUser']));
    });

    it('is not sent when the order is rolled back', function () {
        try {
            DB::transaction(function () {
                fundedOrder();

                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        expect(DB::table('jobs')->count())->toBe(0);
    });

    it('sends another contract’s approvers nothing', function () {
        $other = clientWorld();
        $this->w = orderWorld(approvals: ['mode' => 'client_admin'], legacy: true);
        fundedOrder();

        expect(implode(' ', drainOrderEmails()))->not->toContain(emailOf($other['owner']))->not->toContain(emailOf($other['eastAdmin']));
    });

    it('sends nothing for a Southern Uniforms step', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        fundedOrder();

        expect(collect(drainOrderEmails())->filter(fn (string $line): bool => str_contains($line, 'Approval needed'))->all())->toBe([]);
    });

    it('sends nothing for the second step of two when that step is Southern Uniforms', function () {
        $this->w = orderWorld(approvals: ['mode' => 'both'], legacy: true);
        $id = fundedOrder();
        drainOrderEmails();
        actAs($this->w['owner']);
        app(OrderApprovals::class)->approve($id, $this->w['owner']);

        // Step 2 is Southern Uniforms: nothing is queued, and the buyer hears nothing yet.
        expect(DB::table('jobs')->count())->toBe(0);
    });
});

describe('approval result', function () {
    it('goes to the buyer once, on the final approval only', function () {
        $this->w = orderWorld(approvals: ['mode' => 'both'], legacy: true);
        $id = fundedOrder();
        drainOrderEmails();

        actAs($this->w['owner']);
        app(OrderApprovals::class)->approve($id, $this->w['owner']);
        expect(DB::table('jobs')->count())->toBe(0);

        app(OrderApprovals::class)->approve($id, signedIn(staffWith(['Approve:Order'])));

        expect(drainOrderEmails())->toBe([emailOf($this->w['eastUser'])." | Order #{$id} approved"]);
    });

    it('says rejected when the order is rejected, and is off when the contract switched it off', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        $id = fundedOrder();
        drainOrderEmails();
        app(OrderApprovals::class)->reject($id, signedIn(staffWith(['Approve:Order'])), 'Not needed');

        expect(drainOrderEmails())->toBe([emailOf($this->w['eastUser'])." | Order #{$id} rejected"]);

        $second = fundedOrder();
        drainOrderEmails();
        switchOff(EmailType::ApprovalResult);
        app(OrderApprovals::class)->reject($second, signedIn(staffWith(['Approve:Order'])), 'Not needed');

        expect(drainOrderEmails())->toBe([]);
    });

    it('is not sent when the decision is rolled back', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        $id = fundedOrder();
        drainOrderEmails();
        $staff = signedIn(staffWith(['Approve:Order']));

        try {
            DB::transaction(function () use ($id, $staff) {
                app(OrderApprovals::class)->approve($id, $staff);

                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        expect(DB::table('jobs')->count())->toBe(0)->and(stateOf($id))->toBe('awaiting_approval');
    });

    it('sends another contract’s people nothing', function () {
        $other = clientWorld();
        $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        $id = fundedOrder();
        drainOrderEmails();
        app(OrderApprovals::class)->approve($id, signedIn(staffWith(['Approve:Order'])));

        expect(implode(' ', drainOrderEmails()))->toContain(emailOf($this->w['eastUser']))->not->toContain(emailOf($other['eastUser']));
    });
});

describe('card receipt', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'none']);
    });

    it('goes to the card payer once when the payment is confirmed, never again on a replay', function () {
        $id = cardOrder();
        drainOrderEmails();

        expect(app(OrderPayments::class)->received($id))->toBeTrue();
        expect(drainOrderEmails())->toBe([emailOf($this->w['eastUser'])." | Receipt for order #{$id}"]);

        expect(app(OrderPayments::class)->received($id))->toBeFalse()->and(DB::table('jobs')->count())->toBe(0);
    });

    it('is not sent for a late payment that is refunded in full', function () {
        $id = cardOrder();
        drainOrderEmails();
        forceState($id, 'payment_expired');

        expect(app(OrderPayments::class)->received($id))->toBeTrue()->and(DB::table('jobs')->count())->toBe(0);
    });

    it('is not sent when the payment is rolled back', function () {
        $id = cardOrder();
        drainOrderEmails();

        try {
            DB::transaction(function () use ($id) {
                app(OrderPayments::class)->received($id);

                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        expect(DB::table('jobs')->count())->toBe(0);
    });

    it('sends another contract’s people nothing', function () {
        $other = clientWorld();
        $this->w = orderWorld(approvals: ['mode' => 'none']);
        $id = cardOrder();
        drainOrderEmails();
        app(OrderPayments::class)->received($id);

        expect(implode(' ', drainOrderEmails()))->not->toContain(emailOf($other['eastUser']));
    });
});

describe('refund notice', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        FakeSessions::use();
        $id = cardOrder();
        app(OrderPayments::class)->received($id);
        app(OrderExits::class)->cancel($id, signedIn(staffWith(['Cancel:Order'])), 'Changed my mind');
        $this->request = RefundRequest::query()->where('order_id', $id)->firstOrFail();
        $this->id = $id;
        drainOrderEmails();
        $this->refund = fn (string $status = 'succeeded'): array => [
            'id' => 're_1', 'amount' => $this->request->amount_cents, 'status' => $status, 'payment_intent' => $this->request->payment_intent_id,
            'metadata' => [RefundSender::METADATA_KEY => (string) $this->request->id],
        ];
    });

    it('is sent to the card payer when the refund succeeds, and not for a replay or a failure', function () {
        expect(app(RefundReconciler::class)->apply(($this->refund)('pending')))->toBe('ignored:refund_not_settled')
            ->and(DB::table('jobs')->count())->toBe(0);

        expect(app(RefundReconciler::class)->apply(($this->refund)()))->toBe('processed:refund_done');
        expect(drainOrderEmails())->toBe([emailOf($this->w['eastUser'])." | Refund for order #{$this->id}"]);

        expect(app(RefundReconciler::class)->apply(($this->refund)()))->toBe('ignored:already_settled')
            ->and(DB::table('jobs')->count())->toBe(0);
    });

    it('is not sent when the refund fails', function () {
        app(RefundReconciler::class)->apply(($this->refund)('failed'));

        // The payer gets no refund notice. The failed refund does raise a payment alert, which is now emailed to the super admins (S2a).
        expect(implode("\n", drainOrderEmails()))->not->toContain('Refund for order')->toContain('Security alert: Payment needs a person');
    });

    it('is not sent when the settlement is rolled back', function () {
        try {
            DB::transaction(function () {
                app(RefundReconciler::class)->apply(($this->refund)());

                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        expect(DB::table('jobs')->count())->toBe(0);
    });
});

describe('through the real checkout', function () {
    beforeEach(function () {
        $this->w = shopWorld();
        $this->person = $this->w['eastUser'];
        $this->place = fn (string $key) => app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], $key);
    });

    it('sends one confirmation with the order’s own address, and none when the same checkout is retried', function () {
        stockCart($this->person, $this->w['tops'], 1);
        $key = (string) Str::uuid();
        $order = ($this->place)($key);
        ($this->place)($key);

        expect(DB::table('jobs')->count())->toBe(1);

        $this->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();
        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
        $html = $messages[0]->getOriginalMessage()->getHtmlBody();

        expect($messages)->toHaveCount(1)
            ->and($messages[0]->getOriginalMessage()->getSubject())->toBe("Order #{$order->order_id} received")
            ->and($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe(emailOf($this->person))
            ->and($html)->toContain('1 East Street')->toContain('/orders?')->toContain('signature=');
    });

    it('sends nothing when the checkout is refused', function () {
        actAs($this->person);

        expect(fn () => ($this->place)((string) Str::uuid()))->toThrow(CartRefused::class)
            ->and(DB::table('jobs')->count())->toBe(0);
    });
});

describe('after the commit', function () {
    /** With the sync queue a job runs the moment it is dispatched, so it shows exactly when the email is released. */
    it('releases an order email only when the surrounding transaction commits', function () {
        config(['queue.default' => 'sync']);
        $this->w = orderWorld(approvals: ['mode' => 'none']);
        $delivered = fn (): int => count(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all());

        try {
            DB::transaction(function () use ($delivered) {
                fundedOrder();
                expect($delivered())->toBe(0);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        expect($delivered())->toBe(0);

        DB::transaction(function () use ($delivered) {
            fundedOrder();
            expect($delivered())->toBe(0);
        });

        expect($delivered())->toBe(1);
    });
});
