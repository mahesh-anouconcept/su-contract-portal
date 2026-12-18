<?php

use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Jobs\ExpireOrders;
use App\Models\OrderApproval;
use App\Orders\OrderApprovals;
use App\Support\ContractContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->w = orderWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    $this->line = fn () => [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)];
    $this->a = submitOrder($this->w['eastUser'], $this->w['eastUser'], ($this->line)());
    $this->b = submitOrder($this->w['eastUser'], $this->w['eastUser'], ($this->line)());
    $this->west = submitOrder($this->w['westUser'], $this->w['westUser'], ($this->line)());
    $this->own = submitOrder($this->w['eastAdmin'], $this->w['eastAdmin'], ($this->line)());
    $this->ownerOwn = submitOrder($this->w['owner'], $this->w['owner'], ($this->line)());
    $this->theirs = orderWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    $this->theirOrder = submitOrder($this->theirs['eastUser'], $this->theirs['eastUser'], [plannedLine($this->theirs['product'], 1, group: $this->theirs['tops']->id)]);
    app(ContractContext::class)->set($this->w['contract']);
    usePanel('portal');
});

describe('the approvals inbox, bulk approve and badge', function () {
    // The client step is "the main admin approves": the inbox is the main admin's (a branch admin holding the permission has none).
    it('approves the selected orders and leaves the others', function () {
        actAs($this->w['owner']);

        Livewire::test(OrderApprovalsInbox::class)
            ->selectTableRecords([orderOf($this->a)->getKey(), orderOf($this->b)->getKey()])
            ->callAction(TestAction::make('approveSelected')->table()->bulk())
            ->assertNotified('2 orders approved');

        expect(stateOf($this->a))->toBe('approved')->and(stateOf($this->b))->toBe('approved')
            ->and(stateOf($this->west))->toBe('awaiting_approval')->and(stateOf($this->own))->toBe('awaiting_approval');
    });

    it('never approves the main admin’s own order or another contract’s order, even when crafted into the selection, and gives a branch admin no inbox', function () {
        actAs($this->w['owner']);
        $before = orderData();

        Livewire::test(OrderApprovalsInbox::class)
            ->selectTableRecords([orderOf($this->ownerOwn)->getKey(), (int) DB::table('order_details')->where('order_id', $this->theirOrder)->value('id')])
            ->callAction(TestAction::make('approveSelected')->table()->bulk());

        expect(orderData())->toBe($before);

        actAs($this->w['eastAdmin']);
        Livewire::test(OrderApprovalsInbox::class)->assertForbidden();
        expect(fn () => app(OrderApprovals::class)->approve($this->a, $this->w['eastAdmin']))->toThrow(AuthorizationException::class)
            ->and(orderData())->toBe($before);
    });

    it('reports an order that cannot be approved and still approves the rest', function () {
        actAs($this->w['owner']);
        $page = Livewire::test(OrderApprovalsInbox::class)->selectTableRecords([orderOf($this->a)->getKey(), orderOf($this->b)->getKey()]);
        app(OrderApprovals::class)->reject($this->a, $this->w['owner'], 'Changed my mind');
        actAs($this->w['owner']);

        $page->callAction(TestAction::make('approveSelected')->table()->bulk())->assertNotified('1 order approved');

        expect(stateOf($this->a))->toBe('rejected')->and(stateOf($this->b))->toBe('approved');
    });

    it('shows a badge with the number waiting, only to the main admin', function () {
        actAs($this->w['owner']);
        expect(OrderApprovalsInbox::getNavigationBadge())->toBe('4'); // the east user's two, the west user's and the east admin's; not their own

        foreach (['eastUser', 'eastAdmin', 'westAdmin'] as $who) {
            actAs($this->w[$who]);
            expect(OrderApprovalsInbox::getNavigationBadge())->toBeNull();
        }
    });

    it('refuses the bulk action to someone without the permission', function () {
        actAs($this->w['eastUser']);
        Livewire::test(OrderApprovalsInbox::class)->assertForbidden();
    });
});

describe('a client step with no main admin to decide it', function () {
    it('goes to Southern Uniforms at the next hourly run, audited, even though a manager holds the approve permission', function () {
        $owner = $this->w['owner'];
        $owner->forceFill(['deactivated_at' => now()])->save(); // quietly, with no re-route, as old data could be

        expect(app(OrderApprovals::class)->holdsApprovalOver($this->w['eastAdmin'], $this->w['eastUser']))->toBeTrue()
            ->and(app(OrderApprovals::class)->mayApprove($this->w['eastAdmin'], $this->w['eastUser']))->toBeFalse()
            ->and(OrderApproval::query()->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING)->count())->toBeGreaterThan(0);

        ExpireOrders::dispatch($this->w['contract']->id);
        app(ContractContext::class)->set($this->w['contract']);

        expect(OrderApproval::query()->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING)->count())->toBe(0)
            ->and(OrderApproval::query()->where('order_id', orderOf($this->a)->order_id)->where('kind', OrderApproval::SU)->where('decision', OrderApproval::PENDING)->count())->toBe(1)
            ->and(OrderApproval::query()->where('order_id', orderOf($this->a)->order_id)->firstOrFail()->audits()->where('event', 'updated')->count())->toBeGreaterThan(0);
    });

    it('is left alone while the main admin is there', function () {
        $before = OrderApproval::query()->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING)->count();

        ExpireOrders::dispatch($this->w['contract']->id);
        app(ContractContext::class)->set($this->w['contract']);

        expect(OrderApproval::query()->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING)->count())->toBe($before);
    });
});
