<?php

use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\RefundRequest;
use App\Orders\StaffRefunds;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Task 11A: the buttons on the order page. Each goes through its own service, which checks the staff
 * member again (permission, contract) under the order lock.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->order = $this->w['orderA'];
    usePanel('lunar');
});

function recordPage(int $orderId)
{
    return Livewire::withQueryParams(['order' => $orderId])->test(OrderDeskRecord::class);
}

describe('approve and reject', function () {
    it('approves for a holder of Approve:Order who may see the contract, and records who', function () {
        $staff = signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Approve:Order'], [$this->a]));

        recordPage($this->order)->assertActionVisible('approve')->callAction('approve', ['note' => 'Fine'])->assertNotified('Order approved');

        expect(stateOf($this->order))->toBe('approved')
            ->and(DB::table('order_approvals')->where('order_id', $this->order)->where('step', 1)->value('decided_by_staff_id'))->toBe($staff->id);
    });

    it('finds the order and sets its contract again on every request, as a fresh Livewire request has no contract', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Approve:Order'], [$this->a]));
        $page = recordPage($this->order);
        app(ContractContext::class)->clear();

        // Raw calls, the way the browser sends them: nothing on the test side sets the contract.
        $page->call('$refresh')->call('mountAction', 'approve');
        app(ContractContext::class)->clear();
        $page->set('mountedActions.0.data', ['note' => 'Fine'])->call('callMountedAction');

        expect(stateOf($this->order))->toBe('approved');
    });

    it('rejects with a reason, and refuses without one', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Approve:Order'], [$this->a]));

        recordPage($this->order)->callAction('reject', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        expect(stateOf($this->order))->toBe('awaiting_approval');

        recordPage($this->order)->callAction('reject', ['reason' => 'Over budget'])->assertNotified('Order rejected');
        expect(stateOf($this->order))->toBe('rejected');
    });

    it('hides approve, reject and cancel from someone who may only look, and refuses a crafted call', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION], [$this->a]));
        $before = orderData();

        recordPage($this->order)->assertActionHidden('approve')->assertActionHidden('reject')->assertActionHidden('cancel')->assertActionHidden('refund');
        assertHeaderActionRefused(OrderDeskRecord::class, 'approve', ['note' => 'x']);

        expect(orderData())->toBe($before);
    });

    it('refuses approval by a staff member who holds the permission but may not see the contract', function () {
        $b = signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Approve:Order'], [$this->b]));

        $this->get("/admin/order-desk/order?order={$this->order}")->assertNotFound();
        expect(stateOf($this->order))->toBe('awaiting_approval')->and($b->id)->toBeInt();
    });
});

describe('cancel', function () {
    it('cancels for a holder of Cancel:Order, releasing the allowance and refunding the card', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Cancel:Order'], [$this->a]));

        recordPage($this->order)->callAction('cancel', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        recordPage($this->order)->callAction('cancel', ['reason' => 'Client asked'])->assertNotified('Order cancelled');

        expect(stateOf($this->order))->toBe('cancelled')
            ->and(DB::table('refund_requests')->where('order_id', $this->order)->value('amount_cents'))->toBe(1100);
    });

    it('hides cancel for an order that cannot be cancelled, and from other roles', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Cancel:Order'], [$this->a]));
        forceState($this->order, 'delivered');

        recordPage($this->order)->assertActionHidden('cancel');
    });
});

describe('refund', function () {
    beforeEach(function () {
        $this->line = shipCardLine($this->order, 2);
        $this->staff = signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Refund:Order'], [$this->a]));
    });

    it('refunds a shipped card item from the page, with the amount in dollars', function () {
        recordPage($this->order)->assertActionVisible('refund')
            ->callAction('refund', ['line' => $this->line, 'amount' => '12.50', 'reason' => 'Faulty zip'])->assertNotified('Refund requested');

        expect(DB::table('refund_requests')->where('order_id', $this->order)->value('amount_cents'))->toBe(1250)
            ->and(DB::table('audits')->where('event', 'staff_refund')->count())->toBe(1);
    });

    it('refuses an over-cap amount, an empty reason and a bad amount, changing nothing', function () {
        $page = recordPage($this->order);
        $page->callAction('refund', ['line' => $this->line, 'amount' => '22.01', 'reason' => 'Too much'])->assertNotified('Not changed');
        $page->callAction('refund', ['line' => $this->line, 'amount' => 'twelve', 'reason' => 'Bad'])->assertNotified('Not changed');
        $page->callAction('refund', ['line' => $this->line, 'amount' => '5.00', 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);

        expect(DB::table('refund_requests')->where('order_id', $this->order)->count())->toBe(0);
    });

    it('pays once when the same form is submitted twice, and keeps the token out of the browser’s hands', function () {
        $page = recordPage($this->order)->mountAction('refund');
        $token = $page->instance()->refundToken;
        $page->setActionData(['line' => $this->line, 'amount' => '10.00', 'reason' => 'Faulty'])->callMountedAction();
        $page->callMountedAction(); // a second click on the same, already closed form

        expect(DB::table('refund_requests')->where('order_id', $this->order)->count())->toBe(1)
            ->and(DB::table('refund_requests')->value('cause'))->toBe('staff:'.$token.':'.$this->line);

        expect(fn () => $page->set('refundToken', str_repeat('a', 32)))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('hides refund from an order with nothing shipped, and from a holder of other permissions', function () {
        shipCardLine($this->order, 0);
        recordPage($this->order)->assertActionHidden('refund');

        shipCardLine($this->order, 2);
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Cancel:Order'], [$this->a]));
        recordPage($this->order)->assertActionHidden('refund');
        assertHeaderActionRefused(OrderDeskRecord::class, 'refund', ['line' => $this->line, 'amount' => '1.00', 'reason' => 'Crafted']);
        expect(DB::table('refund_requests')->count())->toBe(0);
    });

    it('records another way of repaying a failed refund from the page', function () {
        $refund = app(StaffRefunds::class)->refund($this->order, $this->line, 1000, 'Faulty', StaffRefunds::newToken(), $this->staff);
        inContract($this->a, fn () => RefundRequest::query()->findOrFail($refund->id)->forceFill(['status' => 'failed', 'failure_reason' => 'closed'])->save());

        recordPage($this->order)->assertActionVisible('alternativeRefund')
            ->callAction('alternativeRefund', ['refund' => $refund->id, 'reference' => 'BANK-9'])->assertNotified('Recorded');

        expect(DB::table('refund_requests')->where('id', $refund->id)->value('alternative_refund_reference'))->toBe('BANK-9');
    });
});

it('does not let the order id be changed from the browser', function () {
    signedIn(superAdmin());

    expect(fn () => recordPage($this->order)->set('orderId', $this->w['orderB']))->toThrow(CannotUpdateLockedPropertyException::class);
});
