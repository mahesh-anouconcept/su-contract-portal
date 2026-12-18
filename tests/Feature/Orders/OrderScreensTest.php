<?php

use App\Enums\Payer;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Models\Membership;
use App\Orders\OrderApprovals;
use App\Orders\OrderPayments;
use App\Orders\OrderSummary;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The approvals inboxes: the client admin's (client panel) and Southern Uniforms' (staff panel).
 * The screens only call OrderApprovals, which checks the person again.
 */

function browseOrdersAs(Membership $membership): void
{
    actAs($membership);
    app(ContractContext::class)->clear();
}

beforeEach(function () {
    Notification::fake();
    $this->w = orderWorld(approvals: ['mode' => 'both'], legacy: true);
    $this->east = submitOrder($this->w['eastUser'], $this->w['eastUser'], [
        plannedLine($this->w['product'], 2, group: $this->w['tops']->id),
        plannedLine($this->w['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($this->east);
    $this->west = submitOrder($this->w['westUser'], $this->w['westUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
});

describe('the client inbox', function () {
    beforeEach(fn () => usePanel('portal'));

    it('shows the main admin the contract’s orders, with the lines, who pays and the allowance effect, and a branch admin no inbox', function () {
        browseOrdersAs($this->w['eastAdmin']);
        $this->get('/approvals')->assertForbidden();

        browseOrdersAs($this->w['owner']);
        $this->get('/approvals')->assertOk()->assertSee($this->w['eastUser']->user->name)->assertSee($this->w['westUser']->user->name);
        app(ContractContext::class)->set($this->w['contract']);

        Livewire::test(OrderApprovalsInbox::class)
            ->assertCanSeeTableRecords([orderOf($this->east), orderOf($this->west)])
            ->mountTableAction('view', orderOf($this->east))
            ->assertHasNoErrors();

        $html = view('filament.orders.summary', ['summary' => app(OrderSummary::class)->for($this->east)])->render();
        expect($html)->toContain('Paid by card')->toContain('Uses 2 from the Tops allowance')->toContain('$22.00')->toContain('$11.00')
            ->toContain(e($this->w['eastUser']->user->name))->toContain('waiting for the main admin')
            ->and(app(OrderSummary::class)->for($this->east)['trail'][0]['text'])->toContain('Draft to Waiting for payment');
    });

    it('shows nothing to someone without “See their team’s orders waiting for approval”, and refuses the page', function () {
        foreach (['eastUser'] as $who) {
            browseOrdersAs($this->w[$who]);
            $this->get('/approvals')->assertForbidden();
        }
    });

    it('approves, then the order moves to Southern Uniforms (both mode), and the admin can’t act on it again', function () {
        actAs($this->w['owner']);

        Livewire::test(OrderApprovalsInbox::class)
            ->callTableAction('approve', orderOf($this->east), data: ['note' => 'OK'])
            ->assertNotified('Order approved');

        expect(stateOf($this->east))->toBe('awaiting_approval')
            ->and(DB::table('order_approvals')->where('order_id', $this->east)->pluck('kind', 'step')->all())->toBe([1 => 'client_admin', 2 => 'su']);

        Livewire::test(OrderApprovalsInbox::class)->assertCanNotSeeTableRecords([orderOf($this->east)]);
    });

    it('rejects with a reason, releasing the allowance and refunding the card', function () {
        actAs($this->w['owner']);

        Livewire::test(OrderApprovalsInbox::class)
            ->callTableAction('reject', orderOf($this->east), data: ['reason' => ''])->assertHasTableActionErrors(['reason' => 'required']);
        Livewire::test(OrderApprovalsInbox::class)
            ->callTableAction('reject', orderOf($this->east), data: ['reason' => 'Not this month'])->assertNotified('Order rejected');

        expect(stateOf($this->east))->toBe('rejected')->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([2, 0, 0])
            ->and(DB::table('refund_requests')->where('order_id', $this->east)->value('amount_cents'))->toBe(1100);
    });

    it('refuses a branch admin, and the main admin approving their own order', function () {
        // A branch admin with the permission has no inbox: the page and a crafted call are both refused.
        browseOrdersAs($this->w['eastAdmin']);
        $this->get('/approvals')->assertForbidden();
        app(ContractContext::class)->set($this->w['contract']);
        $before = orderData();
        expect(fn () => app(OrderApprovals::class)->approve($this->east, $this->w['eastAdmin']))->toThrow(AuthorizationException::class)
            ->and(orderData())->toBe($before);

        $own = submitOrder($this->w['owner'], $this->w['owner'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        actAs($this->w['owner']);
        session()->forget('filament.notifications');
        $before = orderData();
        assertTableActionRefused(OrderApprovalsInbox::class, 'approve', orderOf($own));
        expect(orderData())->toBe($before)->and(stateOf($own))->toBe('awaiting_approval');
    });
});

describe('the staff inbox', function () {
    beforeEach(function () {
        // Move both orders to the Southern Uniforms step.
        actAs($this->w['owner']);
        app(OrderApprovals::class)->approve($this->east, $this->w['owner']);
        app(OrderApprovals::class)->approve($this->west, $this->w['owner']);
        $this->contract = $this->w['contract'];
        usePanel('lunar');
    });

    it('opens only for staff with Approve:Order, and lists every contract with no picker', function () {
        signedIn(staffWith(['Approve:Order']));
        $this->get('/admin/order-approvals?contract='.$this->contract->slug)->assertOk()->assertSee($this->w['eastUser']->user->name);
        $this->get('/admin/order-approvals')->assertOk()->assertDontSee('Choose a contract to start.')->assertSee($this->w['eastUser']->user->name);

        $this->flushSession();
        signedIn(staffWith(['Adjust:Allowance', 'Cancel:Order']));
        $this->get('/admin/order-approvals?contract='.$this->contract->slug)->assertForbidden();
    });

    it('approves an order, and records who', function () {
        $staff = signedIn(staffWith(['Approve:Order']));

        Livewire::withQueryParams(['contract' => $this->contract->slug])->test(OrderApprovalsPage::class)
            ->assertSee($this->w['eastUser']->user->name)
            ->callTableAction('approve', orderOf($this->east), data: ['note' => 'Fine'])
            ->assertNotified('Order approved');

        expect(stateOf($this->east))->toBe('approved')
            ->and(DB::table('order_approvals')->where('order_id', $this->east)->where('step', 2)->value('decided_by_staff_id'))->toBe($staff->id);
    });

    it('rejects an order with a reason', function () {
        signedIn(staffWith(['Approve:Order']));

        Livewire::withQueryParams(['contract' => $this->contract->slug])->test(OrderApprovalsPage::class)
            ->callTableAction('reject', orderOf($this->west), data: ['reason' => 'Over budget'])->assertNotified('Order rejected');

        expect(stateOf($this->west))->toBe('rejected');
    });

    it('does not list orders still waiting for the client step', function () {
        $third = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        app(OrderPayments::class)->received($third);
        signedIn(staffWith(['Approve:Order']));

        Livewire::withQueryParams(['contract' => $this->contract->slug])->test(OrderApprovalsPage::class)
            ->assertCanNotSeeTableRecords([orderOf($third)])->assertCanSeeTableRecords([orderOf($this->east)]);
    });
});
