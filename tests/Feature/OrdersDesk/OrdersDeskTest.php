<?php

use App\Enums\OrderState;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\OrderDetail;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Task 11A: the orders desk. Staff with ViewAny:OrderDetail see every order, in every state, in the
 * contracts they may see, and nothing of any other contract.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->orderA = $this->w['orderA'];
    $this->orderB = $this->w['orderB'];
    usePanel('lunar');
});

function deskRecord(int $orderId): OrderDetail
{
    return OrderDetail::query()->withoutGlobalScopes()->where('order_id', $orderId)->firstOrFail();
}

describe('who may open the desk (both directions)', function () {
    it('opens for a holder of ViewAny:OrderDetail', function () {
        signedIn(staffWith([OrdersDesk::PERMISSION]));

        $this->get('/admin/order-desk')->assertOk()->assertSee('Orders desk');
    });

    it('is refused to the same permission without an authenticator app, to every other role, and to a client user', function () {
        foreach ([
            staffMember(mfa: false, roles: [roleWith([OrdersDesk::PERMISSION])->name]),
            staffWith(['Approve:Order', 'Cancel:Order', 'Refund:Order', 'Export:OrderDetail', 'ViewAny:Membership', 'ViewAny:Contract']),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/order-desk')->status())->not->toBe(200);
            $this->get("/admin/order-desk/order?order={$this->orderA}")->assertStatus($refused->app_authentication_secret === null ? 302 : 403);
        }

        $this->flushSession();
        actAs($this->w['a']['owner']);
        expect($this->get('/admin/order-desk')->status())->not->toBe(200);
    });

    it('lets a super admin in', function () {
        signedIn(superAdmin());

        $this->get('/admin/order-desk')->assertOk();
    });
});

describe('what the desk lists', function () {
    it('lists both contracts’ orders for a super admin, in every state, with no default filter', function () {
        signedIn(superAdmin());
        forceState($this->orderB, 'shipped');
        $page = Livewire::test(OrdersDesk::class);

        $page->assertCanSeeTableRecords([deskRecord($this->orderA), deskRecord($this->orderB)])
            ->assertSee($this->a->name)->assertSee($this->b->name)->assertSee('Shipped')->assertSee('Waiting for approval');

        foreach (OrderState::cases() as $state) {
            forceState($this->orderA, $state->value);
            Livewire::test(OrdersDesk::class)->assertCanSeeTableRecords([deskRecord($this->orderA)]);
        }
    });

    it('lists only contract A for a staff member limited to A, and 404s contract B’s order by id', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION], [$this->a]));

        Livewire::test(OrdersDesk::class)->assertCanSeeTableRecords([deskRecord($this->orderA)])->assertCanNotSeeTableRecords([deskRecord($this->orderB)])
            ->assertDontSee($this->b->name);

        $this->get("/admin/contracts/{$this->a->slug}/orders/{$this->orderA}")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}/orders/{$this->orderB}")->assertNotFound();
        $this->get("/admin/contracts/{$this->a->slug}/orders/{$this->orderB}")->assertNotFound();
        $this->get("/admin/order-desk/order?order={$this->orderB}")->assertNotFound();
        $this->get("/admin/contracts/{$this->a->slug}/orders/999999")->assertNotFound();
        $this->get('/admin/order-desk/order?order=999999')->assertNotFound();
        $this->get('/admin/order-desk/order')->assertNotFound();
    });

    it('lists nothing for a limited staff member with no contracts', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION]));

        Livewire::test(OrdersDesk::class)->assertCanNotSeeTableRecords([deskRecord($this->orderA), deskRecord($this->orderB)])->assertSee('No orders to show');
        $this->get("/admin/order-desk/order?order={$this->orderA}")->assertNotFound();
        $this->get("/admin/contracts/{$this->a->slug}/orders/{$this->orderA}")->assertNotFound();
    });

    it('does not let a contract filter, search or crafted filter value reach another contract', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION], [$this->a]));

        Livewire::test(OrdersDesk::class)
            ->filterTable('contract', $this->b->id)->assertCanNotSeeTableRecords([deskRecord($this->orderA), deskRecord($this->orderB)])
            ->removeTableFilters()
            ->searchTable('#'.$this->orderB)->assertCanNotSeeTableRecords([deskRecord($this->orderB)])
            ->searchTable($this->w['b']['eastUser']->user->name)->assertCanNotSeeTableRecords([deskRecord($this->orderB)])
            ->searchTable($this->w['b']['eastUser']->user->email)->assertCanNotSeeTableRecords([deskRecord($this->orderB)]);

        $options = Livewire::test(OrdersDesk::class)->instance()->getTable()->getFilter('contract')->getOptions();
        expect($options)->toHaveKey($this->a->id)->not->toHaveKey($this->b->id);
    });

    it('builds the status filter from every OrderState case, grouped, and filters by each', function () {
        $options = OrdersDesk::stateOptions();
        $flat = collect($options)->flatMap(fn (array $group): array => $group)->all();

        expect(array_keys($flat))->toEqualCanonicalizing(array_map(fn (OrderState $state): string => $state->value, OrderState::cases()))
            ->and(array_keys($options))->toContain('In transit', 'Ended', 'Waiting');

        signedIn(superAdmin());
        foreach (OrderState::cases() as $state) {
            forceState($this->orderA, $state->value);
            $page = Livewire::test(OrdersDesk::class)->filterTable('state', $state->value)->assertCanSeeTableRecords([deskRecord($this->orderA)]);
            $page->filterTable('state', $state === OrderState::Draft ? OrderState::Cancelled->value : OrderState::Draft->value)->assertCanNotSeeTableRecords([deskRecord($this->orderA)]);
        }
    });

    it('searches by order number, person name and email, and stays inside the query budget', function () {
        signedIn(superAdmin());
        // The search also matches emails, and a faker email can hold the digits of an order number. Letters-only emails cannot.
        foreach (['a', 'b'] as $contract) {
            $this->w[$contract]['eastUser']->user->forceFill(['email' => 'zq-'.fake()->unique()->lexify('????????????').'@example.test'])->save();
        }
        $name = $this->w['a']['eastUser']->user->name;

        DB::enableQueryLog();
        $page = Livewire::test(OrdersDesk::class)->searchTable((string) $this->orderA);
        $page->assertCanSeeTableRecords([deskRecord($this->orderA)])->assertCanNotSeeTableRecords([deskRecord($this->orderB)]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        Livewire::test(OrdersDesk::class)->searchTable($name)->assertCanSeeTableRecords([deskRecord($this->orderA)]);
        Livewire::test(OrdersDesk::class)->searchTable($this->w['b']['eastUser']->user->email)->assertCanSeeTableRecords([deskRecord($this->orderB)])
            ->assertCanNotSeeTableRecords([deskRecord($this->orderA)]);
        Livewire::test(OrdersDesk::class)->searchTable('no such person anywhere')->assertCanNotSeeTableRecords([deskRecord($this->orderA), deskRecord($this->orderB)]);

        // A page of orders and a search cost a fixed number of queries, however many orders there are.
        expect($queries)->toBeLessThan(60);
    });

    it('shows the delivery date and the billable-from date, and “Cycle not set” for an old version', function () {
        $c = orderWorld(allowance: 10);
        $order = inContract($c['contract'], fn () => orderUnderCycle($c, 14));
        deliverOrder($order, $c['contract'], '2027-03-01 02:00:00');
        $none = inContract($c['contract'], fn () => orderUnderCycle($c, null));
        deliverOrder($none, $c['contract'], '2027-03-02 02:00:00');
        signedIn(superAdmin());

        Livewire::test(OrdersDesk::class)->assertSee('1 Mar 2027, 1:00pm')->assertSee('15 Mar 2027')->assertSee('Cycle not set');
    });
});

describe('the order page', function () {
    it('shows the order inside its own contract, with people, lines, who pays and the history', function () {
        signedIn(superAdmin());

        $this->get("/admin/contracts/{$this->b->slug}/orders/{$this->orderB}")->assertOk()
            ->assertSee($this->b->name)->assertSee($this->w['b']['eastUser']->user->name)->assertSee('Paid by card')->assertSee('Billing cycle');
        expect(app(ContractContext::class)->id())->toBe($this->b->id);
    });

    it('ends the page when access is taken away mid-session', function () {
        $staff = limitedStaff([OrdersDesk::PERMISSION], [$this->a]);
        signedIn($staff);
        $page = Livewire::withQueryParams(['order' => $this->orderA])->test(OrderDeskRecord::class);
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertNotFound();
    });

    it('checks the permission before it looks the order up: a refused person gets 403, never 404', function () {
        $staff = limitedStaff([OrdersDesk::PERMISSION], [$this->a]);
        signedIn($staff);
        $page = Livewire::withQueryParams(['order' => $this->orderA])->test(OrderDeskRecord::class);
        // The person is deactivated and the contract is taken away: the order can no longer be found either.
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        $staff->forceFill(['deactivated_at' => now()])->save();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertForbidden();
    });

    it('can’t be pointed at another order with a crafted property', function () {
        signedIn(superAdmin());
        $page = Livewire::withQueryParams(['order' => $this->orderA])->test(OrderDeskRecord::class);

        expect(fn () => $page->set('orderId', $this->orderB))->toThrow(CannotUpdateLockedPropertyException::class);
    });
});
