<?php

use App\Enums\OrderState;
use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Models\AllowanceEntry;
use App\Models\Audit;
use App\Models\OrderStateChange;
use App\Models\RefundRequest;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use App\Orders\OrderRefused;
use App\Orders\OrderStates;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use App\Orders\RefundRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Currency;
use Tests\Support\FakeSessions;

/*
 * Every way an order can end without shipping in full: allowance released exactly once, card
 * refunds requested exactly once and saved with the change, and nothing changes on a repeat.
 */

/** Two funded tops and one paid by card ($11.00), submitted; paid when $paid is true (then waiting for approval). */
function mixedOrder(bool $paid = true, int $funded = 2): int
{
    $t = test();
    $id = submitOrder($t->w['eastUser'], $t->w['eastUser'], [
        ...($funded > 0 ? [plannedLine($t->w['product'], $funded, group: $t->w['tops']->id)] : []),
        plannedLine($t->w['product'], 1, Payer::Employee),
    ]);

    if ($paid) {
        app(OrderPayments::class)->received($id);
    }

    return $id;
}

function releases(): int
{
    return AllowanceEntry::query()->where('type', 'release')->count();
}

beforeEach(function () {
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    FakeSessions::use();
    $this->tops = fn (): array => figures($this->w['eastUser'], $this->w['tops']);
    $this->staff = fn (): Staff => signedIn(staffWith(['Cancel:Order']));
});

describe('cancelling', function () {
    it('releases the allowance, requests the full card refund and ends the order, once', function () {
        $id = mixedOrder();
        expect(($this->tops)())->toBe([0, 2, 0]);
        $staff = ($this->staff)();

        expect(app(OrderExits::class)->cancel($id, $staff, 'Customer asked'))->toBeTrue()
            ->and(stateOf($id))->toBe('cancelled')
            ->and(($this->tops)())->toBe([2, 0, 0])
            ->and(releases())->toBe(2)
            ->and(RefundRequest::query()->get()->map->only(['order_line_id', 'cause', 'amount_cents'])->all())->toBe([['order_line_id' => DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employee')->value('id'), 'cause' => 'exit:cancelled', 'amount_cents' => 1100]])
            ->and(FakeSessions::$expired)->toBe([$id]);

        $before = orderData();
        expect(app(OrderExits::class)->cancel($id, $staff, 'Again'))->toBeFalse()
            ->and(orderData())->toBe($before)->and(releases())->toBe(2)->and(RefundRequest::query()->count())->toBe(1);
    });

    it('requests no refund when nothing was paid by card yet (waiting for payment), and expires the session', function () {
        $id = mixedOrder(paid: false);
        app(OrderExits::class)->cancel($id, ($this->staff)(), 'Changed mind');

        expect(stateOf($id))->toBe('cancelled')->and(RefundRequest::query()->count())->toBe(0)
            ->and(($this->tops)())->toBe([2, 0, 0])->and(FakeSessions::$expired)->toBe([$id]);
    });

    it('lets the person who placed the order cancel it, and nobody else on the client side', function () {
        $id = mixedOrder();
        actAs($this->w['westUser']);
        expect(fn () => app(OrderExits::class)->cancel($id, $this->w['westUser'], 'Mine now'))->toThrow(AuthorizationException::class);
        actAs($this->w['eastAdmin']);
        expect(fn () => app(OrderExits::class)->cancel($id, $this->w['eastAdmin'], 'Boss says'))->toThrow(AuthorizationException::class)
            ->and(stateOf($id))->toBe('awaiting_approval');

        actAs($this->w['eastUser']);
        expect(app(OrderExits::class)->cancel($id, $this->w['eastUser'], 'Changed my mind'))->toBeTrue()
            ->and(stateOf($id))->toBe('cancelled')
            ->and(OrderStateChange::query()->where('to_state', 'cancelled')->sole()->actor_type)->toBe('client');
    });

    it('needs the Cancel:Order permission for staff', function () {
        $id = mixedOrder();
        $without = signedIn(staffWith(['Approve:Order']));

        expect(fn () => app(OrderExits::class)->cancel($id, $without, 'Because'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(OrderExits::class)->cancel($id, ($this->staff)(), '  '))->toThrow(OrderRefused::class)
            ->and(stateOf($id))->toBe('awaiting_approval');
    });

    it('can’t cancel from states that don’t allow it, changing nothing', function () {
        $staff = ($this->staff)();

        foreach (['draft', 'sent_to_shipstation', 'shipped', 'delivered', 'rejected'] as $state) {
            $id = mixedOrder(funded: 0);
            forceState($id, $state);
            $before = orderData();

            expect(fn () => app(OrderExits::class)->cancel($id, $staff, 'Too late'))->toThrow(OrderRefused::class)
                ->and(orderData())->toBe($before);
        }
    });

    it('after part of the order shipped, cancelling the rest releases and refunds only the unshipped units and ends in shipped', function () {
        Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]); // saving an order line reads the order's currency
        $id = mixedOrder();
        forceState($id, 'partially_shipped');
        // One of the two funded tops shipped. The card line is 3 x $11.00 here: one shipped.
        DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employer')->update(['shipped' => 1]);
        DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employee')->update(['quantity' => 3, 'shipped' => 1, 'unit_price' => 1100, 'total' => 3300, 'sub_total' => 3000, 'tax_total' => 300]);

        $staff = ($this->staff)();
        app(OrderExits::class)->cancelRest($id, $staff, 'Rest not needed');

        expect(stateOf($id))->toBe('shipped')
            ->and(releases())->toBe(1)
            ->and(($this->tops)())->toBe([1, 0, 1])
            ->and(RefundRequest::query()->sole()->only(['cause', 'amount_cents']))->toBe(['cause' => 'cancel_rest', 'amount_cents' => 2200])
            ->and(DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employer')->value('cancelled'))->toBe(1)
            ->and(DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employee')->value('cancelled'))->toBe(2);

        // A repeat changes nothing.
        $before = orderData();
        expect(app(OrderExits::class)->cancelRest($id, $staff, 'Again'))->toBeFalse()
            ->and(orderData())->toBe($before);
    });

    it('can’t cancel a partly shipped order as a whole, and can’t cancel the rest of one that is not partly shipped', function () {
        $staff = ($this->staff)();
        $partly = mixedOrder();
        forceState($partly, 'partially_shipped');
        $other = mixedOrder(funded: 0);
        $before = orderData();

        expect(fn () => app(OrderExits::class)->cancel($partly, $staff, 'Too late'))->toThrow(OrderRefused::class)
            ->and(fn () => app(OrderExits::class)->cancelRest($other, $staff, 'Not partly shipped'))->toThrow(OrderRefused::class)
            ->and(orderData())->toBe($before);
    });

    it('needs Cancel:Order to cancel the rest', function () {
        $id = mixedOrder();
        forceState($id, 'partially_shipped');
        $without = signedIn(staffWith(['Approve:Order']));
        $before = orderData();

        expect(fn () => app(OrderExits::class)->cancelRest($id, $without, 'No permission'))->toThrow(AuthorizationException::class)
            ->and(orderData())->toBe($before);
    });

    it('rounds the unshipped value of a card line to whole cents, with nothing lost or invented', function () {
        $line = fn (int $total, int $qty, int $shipped) => new PlacedLine(1, 1, 1, 'Polo', $qty, $shipped, Payer::Employee, null, intdiv($total, $qty), $total, 0);

        expect($line(1001, 3, 0)->unshippedCents())->toBe(1001)
            ->and($line(1001, 3, 1)->unshippedCents())->toBe(667)
            ->and($line(1001, 3, 2)->unshippedCents())->toBe(334)
            ->and($line(1001, 3, 3)->unshippedCents())->toBe(0)
            ->and($line(1001, 3, 1)->unshippedCents() + 334)->toBe(1001);
    });

    it('rolls everything back if a refund can’t be requested: state, releases and refunds all unchanged', function () {
        $id = mixedOrder();
        DB::table('refund_requests')->insert(['contract_id' => $this->w['contract']->id, 'order_id' => $id, 'order_line_id' => DB::table('lunar_order_lines')->where('order_id', $id)->where('payer', 'employee')->value('id'), 'cause' => 'exit:cancelled', 'amount_cents' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $staff = ($this->staff)();
        $before = orderData();

        expect(fn () => app(OrderExits::class)->cancel($id, $staff, 'Will fail'))->toThrow(OrderRefused::class, 'already been requested')
            ->and(orderData())->toBe($before)
            ->and(stateOf($id))->toBe('awaiting_approval')->and(releases())->toBe(0)->and(FakeSessions::$expired)->toBe([]);
    });

    it('keeps the cancellation when Stripe can’t expire the session (a late payment is refunded instead)', function () {
        $id = mixedOrder(paid: false);
        FakeSessions::$fail = true;
        $this->withoutExceptionHandling();

        app(OrderExits::class)->cancel($id, ($this->staff)(), 'Stripe is down');
        expect(stateOf($id))->toBe('cancelled');

        FakeSessions::$fail = false;
        app(OrderPayments::class)->received($id);
        expect(RefundRequest::query()->sole()->only(['cause', 'amount_cents']))->toBe(['cause' => 'late_payment', 'amount_cents' => 1100]);
    });
});

describe('the other side exits', function () {
    it('payment_expired releases the allowance and requests no refund', function () {
        $id = mixedOrder(paid: false);

        expect(app(OrderExits::class)->expirePayment($id))->toBeTrue()
            ->and(stateOf($id))->toBe('payment_expired')->and(($this->tops)())->toBe([2, 0, 0])
            ->and(RefundRequest::query()->count())->toBe(0)->and(FakeSessions::$expired)->toBe([$id])
            ->and(app(OrderExits::class)->expirePayment($id))->toBeFalse()
            ->and(releases())->toBe(2);
    });

    it('payment_expired is refused for an order that is not waiting for payment', function () {
        $id = mixedOrder();

        expect(fn () => app(OrderExits::class)->expirePayment($id))->toThrow(OrderRefused::class)
            ->and(stateOf($id))->toBe('awaiting_approval');
    });

    it('approval_expired releases and refunds, only when a step is overdue, and only once', function () {
        $id = mixedOrder();
        expect(app(OrderExits::class)->expireApproval($id))->toBeFalse()->and(stateOf($id))->toBe('awaiting_approval');

        $this->travelTo(now()->addDays(15));
        expect(app(OrderExits::class)->expireApproval($id))->toBeTrue()
            ->and(stateOf($id))->toBe('approval_expired')->and(($this->tops)())->toBe([2, 0, 0])
            ->and(RefundRequest::query()->sole()->cause)->toBe('exit:approval_expired')
            ->and(app(OrderExits::class)->expireApproval($id))->toBeFalse()
            ->and(releases())->toBe(2)->and(RefundRequest::query()->count())->toBe(1);
    });

    it('rejection after approval expiry, or expiry after rejection, changes nothing', function () {
        $id = mixedOrder();
        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->reject($id, $staff, 'Nope');
        $this->travelTo(now()->addDays(15));
        $before = orderData();

        expect(app(OrderExits::class)->expireApproval($id))->toBeFalse()->and(orderData())->toBe($before);
    });

    it('only the side exits go through leave()', function () {
        $id = mixedOrder();
        $locked = fn () => app(OrderStates::class)->lock($id);

        expect(fn () => DB::transaction(fn () => app(OrderExits::class)->leave($locked(), OrderState::Approved, OrderActor::system('x'), 'no')))->toThrow(OrderRefused::class);
    });
});

describe('a payment that arrives late, twice, or out of order', function () {
    it('records the payment and starts approval while the order waits for payment, once', function () {
        $id = mixedOrder(paid: false);

        expect(app(OrderPayments::class)->received($id))->toBeTrue()
            ->and(stateOf($id))->toBe('awaiting_approval')->and(orderOf($id)->card_paid_at)->not->toBeNull();

        $before = orderData();
        expect(app(OrderPayments::class)->received($id))->toBeFalse()->and(orderData())->toBe($before);
    });

    it('refunds a payment that arrives after the order was cancelled, expired or rejected, once, in full', function () {
        foreach (['cancelled', 'payment_expired', 'rejected', 'approval_expired'] as $state) {
            $id = mixedOrder(paid: false, funded: 0);
            forceState($id, $state);

            expect(app(OrderPayments::class)->received($id))->toBeTrue()
                ->and(RefundRequest::query()->where('order_id', $id)->get()->map->only(['cause', 'amount_cents'])->all())->toBe([['cause' => 'late_payment', 'amount_cents' => 1100]])
                ->and(app(OrderPayments::class)->received($id))->toBeFalse()
                ->and(RefundRequest::query()->where('order_id', $id)->count())->toBe(1);
        }
    });

    it('does nothing for a duplicate event on an order that has moved on, and refuses a draft', function () {
        $id = mixedOrder();
        forceState($id, 'approved');
        $before = orderData();

        expect(app(OrderPayments::class)->received($id))->toBeFalse()->and(orderData())->toBe($before);

        $draft = placeOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'])]);
        expect(fn () => app(OrderPayments::class)->received($draft))->toThrow(OrderRefused::class);
    });
});

describe('refund requests', function () {
    beforeEach(function () {
        $this->id = mixedOrder();
        $this->card = collect(app(PlacedLines::class)->ofOrder($this->id))->firstWhere('payer', Payer::Employee);
        $this->ask = fn (string $cause, int $cents, ?PlacedLine $line = null) => DB::transaction(fn () => app(RefundRequests::class)->request(orderOf($this->id), $line ?? $this->card, $cause, $cents));
    });

    it('never asks for more than was paid for the line, across causes', function () {
        ($this->ask)('edit:1', 400);
        ($this->ask)('edit:2', 700);

        expect(fn () => ($this->ask)('edit:3', 1))->toThrow(OrderRefused::class, 'more than was paid')
            ->and((int) RefundRequest::query()->sum('amount_cents'))->toBe(1100);
    });

    it('lets a failed refund free its share only until staff record the bank transfer', function () {
        $failed = ($this->ask)('edit:1', 1100);
        DB::transaction(fn () => $failed->forceFill(['status' => RefundStatus::Failed])->save());

        // a failed refund no longer counts, so the line can be asked for again...
        $again = ($this->ask)('edit:2', 1100);
        expect($again->amount_cents)->toBe(1100);

        // ...but staff can then no longer record a bank transfer for the first one: the line would pass what the card paid
        expect(fn () => app(RefundRequests::class)->recordAlternativeRefund($failed->id, 'BANK-1'))->toThrow(OrderRefused::class, 'more than was paid')
            ->and(RefundRequest::query()->whereKey($failed->id)->value('alternative_refund_recorded_at'))->toBeNull();
    });

    it('counts a failed refund against the line again once staff record the bank transfer', function () {
        $failed = ($this->ask)('edit:1', 1100);
        DB::transaction(fn () => $failed->forceFill(['status' => RefundStatus::Failed])->save());

        app(RefundRequests::class)->recordAlternativeRefund($failed->id, 'BANK-1');

        expect(fn () => ($this->ask)('edit:2', 1))->toThrow(OrderRefused::class, 'more than was paid');
    });

    it('locks the order before the refund request when recording a bank transfer (the sender locks in the same order)', function () {
        $failed = ($this->ask)('edit:1', 1100);
        DB::transaction(fn () => $failed->forceFill(['status' => RefundStatus::Failed])->save());
        $locks = [];
        DB::listen(function ($q) use (&$locks) {
            if (str_contains($q->sql, 'for update')) {
                $locks[] = str_contains($q->sql, 'order_details') ? 'order' : (str_contains($q->sql, 'refund_requests') ? 'refund' : 'other');
            }
        });

        app(RefundRequests::class)->recordAlternativeRefund($failed->id, 'BANK-1');

        expect(array_slice($locks, 0, 2))->toBe(['order', 'refund']);
    });

    it('refuses a retry of the same cause, but a different cause is a new refund', function () {
        ($this->ask)('edit:1', 100);

        expect(fn () => ($this->ask)('edit:1', 100))->toThrow(OrderRefused::class, 'already been requested')
            ->and(($this->ask)('edit:2', 100)->amount_cents)->toBe(100);
    });

    it('re-reads the line itself: a line that isn’t in this order, or a forged copy of one, is refused', function () {
        $other = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        $theirs = collect(app(PlacedLines::class)->ofOrder($other))->first();
        $forged = new PlacedLine($this->card->id, 1, 1, 'Polo', 1, 0, Payer::Employee, null, 99999, 99999, 0);

        expect(fn () => ($this->ask)('x', 100, $theirs))->toThrow(OrderRefused::class, 'isn’t part of this order')
            ->and(fn () => ($this->ask)('y', 99999, $forged))->toThrow(OrderRefused::class, 'more than was paid')
            ->and(RefundRequest::query()->count())->toBe(0);
    });

    it('refuses an employer line, an unpaid order and a zero amount', function () {
        $employer = collect(app(PlacedLines::class)->ofOrder($this->id))->firstWhere('payer', Payer::Employer);

        expect(fn () => ($this->ask)('x', 100, $employer))->toThrow(OrderRefused::class, 'paid by card')
            ->and(fn () => ($this->ask)('x', 0))->toThrow(OrderRefused::class);

        $unpaid = mixedOrder(paid: false, funded: 0);
        $line = collect(app(PlacedLines::class)->ofOrder($unpaid))->firstWhere('payer', Payer::Employee);
        expect(fn () => DB::transaction(fn () => app(RefundRequests::class)->request(orderOf($unpaid), $line, 'x', 100)))->toThrow(OrderRefused::class, 'Nothing was paid');
    });

    it('is also kept in step by the database: one refund per line and cause, and a positive amount', function () {
        $row = ['contract_id' => $this->w['contract']->id, 'order_id' => $this->id, 'order_line_id' => DB::table('lunar_order_lines')->where('order_id', $this->id)->where('payer', 'employee')->value('id'), 'created_at' => now(), 'updated_at' => now()];

        expect(dbRefuses(fn () => DB::table('refund_requests')->insert([...$row, 'cause' => 'a', 'amount_cents' => 0])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('refund_requests')->insert([...$row, 'cause' => 'a', 'amount_cents' => 5, 'status' => 'lost'])))->toBeTrue();
        DB::table('refund_requests')->insert([...$row, 'cause' => 'a', 'amount_cents' => 5]);
        expect(dbRefuses(fn () => DB::table('refund_requests')->insert([...$row, 'cause' => 'a', 'amount_cents' => 6])))->toBeTrue();
    });
});

it('writes an audit for the state, the releases and the refund of an exit', function () {
    $id = mixedOrder();
    app(OrderExits::class)->cancel($id, ($this->staff)(), 'Audit me');

    $refund = RefundRequest::query()->sole();
    $detail = orderOf($id);

    expect(Audit::query()->where('auditable_type', $refund->getMorphClass())->where('auditable_id', $refund->id)->where('event', 'created')->exists())->toBeTrue()
        ->and(Audit::query()->where('auditable_type', $detail->getMorphClass())->where('auditable_id', $detail->id)->where('event', 'updated')->latest('id')->first()->new_values['state'])->toBe('cancelled')
        ->and(Audit::query()->where('auditable_type', (new AllowanceEntry)->getMorphClass())->where('event', 'created')->count())->toBeGreaterThanOrEqual(2);
});
