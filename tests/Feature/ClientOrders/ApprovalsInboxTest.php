<?php

use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Orders\OrderApprovals;
use App\Support\ContractContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->w = orderWorld(approvals: ['mode' => 'client_admin']);
    $this->line = fn () => [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)];
    $this->a = submitOrder($this->w['eastUser'], $this->w['eastUser'], ($this->line)());
    $this->b = submitOrder($this->w['eastUser'], $this->w['eastUser'], ($this->line)());
    $this->west = submitOrder($this->w['westUser'], $this->w['westUser'], ($this->line)());
    $this->own = submitOrder($this->w['eastAdmin'], $this->w['eastAdmin'], ($this->line)());
    $this->theirs = orderWorld(approvals: ['mode' => 'client_admin']);
    $this->theirOrder = submitOrder($this->theirs['eastUser'], $this->theirs['eastUser'], [plannedLine($this->theirs['product'], 1, group: $this->theirs['tops']->id)]);
    app(ContractContext::class)->set($this->w['contract']);
    usePanel('portal');
});

describe('the approvals inbox, bulk approve and badge', function () {
    it('approves the selected orders and leaves the others', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(OrderApprovalsInbox::class)
            ->selectTableRecords([orderOf($this->a)->getKey(), orderOf($this->b)->getKey()])
            ->callAction(TestAction::make('approveSelected')->table()->bulk())
            ->assertNotified('2 orders approved');

        expect(stateOf($this->a))->toBe('approved')->and(stateOf($this->b))->toBe('approved')
            ->and(stateOf($this->west))->toBe('awaiting_approval')->and(stateOf($this->own))->toBe('awaiting_approval');
    });

    it('never approves an order outside the admin’s team or their own, even when crafted into the selection', function () {
        actAs($this->w['eastAdmin']);
        $before = orderData();

        Livewire::test(OrderApprovalsInbox::class)
            ->selectTableRecords([orderOf($this->west)->getKey(), orderOf($this->own)->getKey(), (int) DB::table('order_details')->where('order_id', $this->theirOrder)->value('id')])
            ->callAction(TestAction::make('approveSelected')->table()->bulk());

        expect(orderData())->toBe($before);
    });

    it('reports an order that cannot be approved and still approves the rest', function () {
        actAs($this->w['eastAdmin']);
        $page = Livewire::test(OrderApprovalsInbox::class)->selectTableRecords([orderOf($this->a)->getKey(), orderOf($this->b)->getKey()]);
        app(OrderApprovals::class)->reject($this->a, $this->w['eastAdmin'], 'Changed my mind');
        actAs($this->w['eastAdmin']);

        $page->callAction(TestAction::make('approveSelected')->table()->bulk())->assertNotified('1 order approved');

        expect(stateOf($this->a))->toBe('rejected')->and(stateOf($this->b))->toBe('approved');
    });

    it('shows a badge with the number waiting, only to approvers', function () {
        actAs($this->w['eastAdmin']);
        expect(OrderApprovalsInbox::getNavigationBadge())->toBe('2');

        actAs($this->w['eastUser']);
        expect(OrderApprovalsInbox::getNavigationBadge())->toBeNull();

        actAs($this->w['westAdmin']);
        expect(OrderApprovalsInbox::getNavigationBadge())->toBe('1');
    });

    it('refuses the bulk action to someone without the permission', function () {
        actAs($this->w['eastUser']);
        Livewire::test(OrderApprovalsInbox::class)->assertForbidden();
    });
});
