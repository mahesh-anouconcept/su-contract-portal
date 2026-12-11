<?php

use App\Allowances\AllowanceRequests;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Models\Invoice;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Reports\StaffInboxReader;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Redesign R2: the staff inboxes list every contract the person may see, with a contract column and filter, saved-view
 * tabs and bulk actions. Staff limited to contract A never get contract B's rows, by tab, filter, bulk selection or id.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->orderA = OrderDetail::query()->withoutGlobalScope(ContractScope::class)->where('order_id', $this->w['orderA'])->firstOrFail();
    $this->orderB = OrderDetail::query()->withoutGlobalScope(ContractScope::class)->where('order_id', $this->w['orderB'])->firstOrFail();
    usePanel('lunar');
});

describe('who may open an inbox (both directions)', function () {
    it('lets a holder in and refuses everyone else', function () {
        foreach (['/admin/order-approvals' => 'Approve:Order', '/admin/order-desk' => 'ViewAny:OrderDetail', '/admin/invoices' => 'ViewAny:Invoice', '/admin/returns-desk' => 'ViewAny:OrderReturn', '/admin/allowances/requests' => 'Adjust:Allowance'] as $url => $permission) {
            $this->flushSession();
            signedIn(staffWith([$permission]));
            $this->get($url)->assertOk();

            $this->flushSession();
            signedIn(staffWith(['View:Reports']));
            $this->get($url)->assertForbidden();
        }
    });
});

describe('approvals across contracts', function () {
    it('shows every contract to a super admin, with a contract column and a filter', function () {
        signedIn(superAdmin());

        Livewire::test(OrderApprovalsPage::class)->assertCanSeeTableRecords([$this->orderA, $this->orderB])
            ->assertTableColumnExists('contract.name')
            ->filterTable('contract', $this->a->id)->assertCanSeeTableRecords([$this->orderA])->assertCanNotSeeTableRecords([$this->orderB]);
    });

    it('shows staff limited to A only A, in rows, counts and the filter choices', function () {
        signedIn(limitedStaff(['Approve:Order'], [$this->a]));

        Livewire::test(OrderApprovalsPage::class)->assertCanSeeTableRecords([$this->orderA])->assertCanNotSeeTableRecords([$this->orderB])
            ->assertSee('Waiting for us')->assertDontSee($this->b->name)
            ->filterTable('contract', $this->b->id)->assertCanNotSeeTableRecords([$this->orderB]);

        expect(app(StaffInboxReader::class)->approvals('us', $this->b->id)->count())->toBe(0);
    });

    it('splits what waits for us from what waits for the client’s approvers', function () {
        signedIn(superAdmin());
        DB::table('order_approvals')->where('contract_id', $this->b->id)->update(['kind' => 'client_admin']);

        Livewire::withQueryParams(['tab' => 'us'])->test(OrderApprovalsPage::class)->assertCanSeeTableRecords([$this->orderA])->assertCanNotSeeTableRecords([$this->orderB]);
        Livewire::withQueryParams(['tab' => 'client'])->test(OrderApprovalsPage::class)->assertCanSeeTableRecords([$this->orderB])->assertCanNotSeeTableRecords([$this->orderA])
            ->assertTableActionDoesNotExist('approve');
    });

    it('ignores an unknown tab and uses the first', function () {
        signedIn(superAdmin());

        Livewire::withQueryParams(['tab' => 'nope'])->test(OrderApprovalsPage::class)->assertCanSeeTableRecords([$this->orderA]);
    });

    it('approves one order inside its own contract', function () {
        signedIn(staffWith(['Approve:Order']));

        Livewire::test(OrderApprovalsPage::class)->callTableAction('approve', $this->orderB, data: ['note' => 'ok'])->assertNotified('Order approved');

        expect(DB::table('order_details')->where('order_id', $this->w['orderB'])->value('state'))->not->toBe('awaiting_approval')
            ->and(DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state'))->toBe('awaiting_approval');
    });

    it('rejects only with a reason', function () {
        signedIn(staffWith(['Approve:Order']));

        Livewire::test(OrderApprovalsPage::class)->callTableAction('reject', $this->orderA, data: ['reason' => ''])->assertHasTableActionErrors(['reason' => 'required']);
        Livewire::test(OrderApprovalsPage::class)->callTableAction('reject', $this->orderA, data: ['reason' => 'ab'])->assertHasTableActionErrors(['reason']);
        expect(DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state'))->toBe('awaiting_approval');

        Livewire::test(OrderApprovalsPage::class)->callTableAction('reject', $this->orderA, data: ['reason' => 'Not on the contract'])->assertNotified('Order rejected');
        expect(DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state'))->toBe('rejected');
    });

    it('approves a selection one by one, skips one that changed meanwhile and says so', function () {
        signedIn(staffWith(['Approve:Order']));
        forceState($this->w['orderB'], 'cancelled');

        Livewire::test(OrderApprovalsPage::class)->callTableBulkAction('approveSelected', [$this->orderA, $this->orderB])->assertNotified('1 order approved');

        expect(DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state'))->not->toBe('awaiting_approval')
            ->and(DB::table('order_details')->where('order_id', $this->w['orderB'])->value('state'))->toBe('cancelled');
        expect(DB::table('audits')->where('auditable_type', 'like', '%OrderDetail')->where('auditable_id', $this->orderA->id)->count())->toBeGreaterThan(0);
    });

    it('never lets limited staff approve another contract’s order through a bulk selection', function () {
        signedIn(limitedStaff(['Approve:Order'], [$this->a]));

        Livewire::test(OrderApprovalsPage::class)->callTableBulkAction('approveSelected', [$this->orderB]);

        expect(DB::table('order_details')->where('order_id', $this->w['orderB'])->value('state'))->toBe('awaiting_approval');
    });

    it('refuses a direct approve or reject of an order in another contract, and changes nothing', function () {
        signedIn(limitedStaff(['Approve:Order'], [$this->a]));

        assertTableActionRefused(OrderApprovalsPage::class, 'approve', $this->orderB, ['note' => 'x']);
        assertTableActionRefused(OrderApprovalsPage::class, 'reject', $this->orderB, ['reason' => 'Not allowed']);

        expect(DB::table('order_details')->where('order_id', $this->w['orderB'])->value('state'))->toBe('awaiting_approval')
            ->and(DB::table('audits')->where('contract_id', $this->b->id)->where('auditable_type', 'like', '%OrderApproval')->where('event', 'updated')->count())->toBe(0);
    });

    it('refuses a direct approve of another contract’s allowance request, and changes nothing', function () {
        $request = inContract($this->b, function () {
            $admin = allowanceAdmin($this->w['b']);
            actAs($admin);

            return app(AllowanceRequests::class)->request($this->w['b']['eastUser'], $this->w['b']['tops']->id, 1, 'Night shifts', null, $admin);
        });
        auth('web')->logout();
        signedIn(limitedStaff(['Adjust:Allowance'], [$this->a]));

        Livewire::test(AllowanceRequestsPage::class)->assertCanNotSeeTableRecords([$request]);
        $page = Livewire::test(AllowanceRequestsPage::class)->call('mountAction', 'approve', [], ['table' => true, 'recordKey' => (string) $request->getKey()]);
        expect($page->instance()->mountedActions)->toBe([]);
        $page->set('mountedActions.0.data', ['note' => 'ok'])->call('callMountedAction')->assertNotNotified('Approved');

        expect(DB::table('allowance_adjustment_requests')->where('id', $request->id)->value('status'))->toBe('pending');
    });

    it('refuses a bulk approve to someone without the permission', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));

        Livewire::test(OrdersDesk::class)->assertTableBulkActionHidden('approveSelected');
    });

    it('rejects a selection with one reason', function () {
        signedIn(staffWith(['Approve:Order']));

        Livewire::test(OrderApprovalsPage::class)->callTableBulkAction('rejectSelected', [$this->orderA, $this->orderB], data: ['reason' => 'Over budget'])->assertNotified('2 orders rejected');
        expect(OrderDetail::query()->withoutGlobalScope(ContractScope::class)->whereIn('order_id', [$this->w['orderA'], $this->w['orderB']])->pluck('state')->map->value->unique()->all())->toBe(['rejected']);
    });
});

describe('the orders desk tabs', function () {
    it('has saved views with counts', function () {
        signedIn(superAdmin());
        forceState($this->w['orderB'], 'approved');

        Livewire::test(OrdersDesk::class)
            ->assertSee('Awaiting approval')->assertSee('To ship')->assertSee('Payment failed')->assertSee('Cancelled')
            ->call('setInboxTab', 'to_ship')->assertCanSeeTableRecords([$this->orderB])->assertCanNotSeeTableRecords([$this->orderA])
            ->call('setInboxTab', 'awaiting_approval')->assertCanSeeTableRecords([$this->orderA])->assertCanNotSeeTableRecords([$this->orderB])
            ->call('setInboxTab', 'bogus')->assertCanSeeTableRecords([$this->orderA]);

        expect(app(StaffInboxReader::class)->orders('to_ship')->count())->toBe(1);
    });

    it('limits every tab and count to the contracts the person may see', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->a]));

        foreach (array_keys(StaffInboxReader::ORDER_TABS) as $tab) {
            expect(app(StaffInboxReader::class)->orders($tab)->pluck('order_details.order_id')->all())->not->toContain($this->w['orderB']);
        }

        Livewire::test(OrdersDesk::class)->assertCanSeeTableRecords([$this->orderA])->assertCanNotSeeTableRecords([$this->orderB]);
    });

    it('exports what the tab shows', function () {
        signedIn(staffWith(['ViewAny:OrderDetail', 'Export:OrderDetail']));
        forceState($this->w['orderB'], 'approved');

        $csv = Livewire::withQueryParams(['tab' => 'to_ship'])->test(OrdersDesk::class)->callAction('export')->effects['download'] ?? null;
        expect($csv)->not->toBeNull();
    });
});

describe('returns, invoices and allowance requests', function () {
    it('lists returns across contracts with tabs and the 5-day target', function () {
        signedIn(superAdmin());

        Livewire::test(ReturnsDesk::class)->assertSee('To inspect')->assertSee('To decide')->assertTableColumnExists('target')->assertTableColumnExists('contract.name');
        expect(app(StaffInboxReader::class)->returns('all')->count())->toBe(0);
    });

    it('limits returns to the contracts the person may see', function () {
        signedIn(limitedStaff(['ViewAny:OrderReturn']));

        expect(app(StaffInboxReader::class)->returns('all')->count())->toBe(0);
        Livewire::test(ReturnsDesk::class)->assertOk();
    });

    it('lists invoices across contracts, limited to A for staff limited to A, with ageing', function () {
        businessDetails();
        $b = invoiceWorld(14);
        $bSent = asStaffSend(draftFor($b));
        $a = invoiceWorld(14);
        $aSent = asStaffSend(draftFor($a));
        app(ContractContext::class)->clear();
        $aRow = Invoice::query()->withoutGlobalScope(ContractScope::class)->whereKey($aSent->id)->firstOrFail();
        $bRow = Invoice::query()->withoutGlobalScope(ContractScope::class)->whereKey($bSent->id)->firstOrFail();

        signedIn(superAdmin());
        Livewire::test(InvoicesPage::class)->assertCanSeeTableRecords([$aRow, $bRow])->assertSee('Current')->assertSee('Over 90 days');

        $this->flushSession();
        signedIn(limitedStaff([InvoicesPage::PERMISSION], [$a['contract']]));
        Livewire::test(InvoicesPage::class)->assertCanSeeTableRecords([$aRow])->assertCanNotSeeTableRecords([$bRow]);
        Livewire::withQueryParams(['tab' => 'issued'])->test(InvoicesPage::class)->assertCanNotSeeTableRecords([$bRow]);
        expect(app(StaffInboxReader::class)->invoices('all', $b['contract']->id)->count())->toBe(0);

        $this->flushSession();
        signedIn(superAdmin());
        $this->travelTo(now()->addDays(40));
        Livewire::withQueryParams(['tab' => 'overdue'])->test(InvoicesPage::class)->assertCanSeeTableRecords([$aRow, $bRow]);
        expect(app(StaffInboxReader::class)->ageing()['1_30']['count'])->toBeGreaterThan(0);
    });

    it('lists allowance requests with a contract column, limited to the contracts the person may see', function () {
        signedIn(limitedStaff(['Adjust:Allowance'], [$this->a]));

        Livewire::test(AllowanceRequestsPage::class)->assertOk()->assertTableColumnExists('contract.name')->assertSee('Waiting');
        expect(app(StaffInboxReader::class)->allowanceRequests('all', $this->b->id)->count())->toBe(0);
    });
});

it('has no picker prompt on the inboxes any more', function () {
    signedIn(superAdmin());

    foreach (['/admin/order-approvals', '/admin/invoices', '/admin/allowances/requests'] as $url) {
        $this->get($url)->assertOk()->assertDontSee('Choose a contract to start.');
    }
});
