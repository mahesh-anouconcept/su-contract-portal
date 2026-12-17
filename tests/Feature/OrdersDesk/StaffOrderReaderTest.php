<?php

use App\Enums\OrderState;
use App\Exceptions\MissingContractContext;
use App\Models\OrderApproval;
use App\Orders\BillableFrom;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/*
 * Task 11A: the staff reader shows only the contracts a staff member may see, and the billable-from
 * date follows the contract version the order was placed under.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->reader = app(StaffOrderReader::class);
});

describe('which orders the reader returns', function () {
    it('returns both contracts’ orders, in every state, to a super admin', function () {
        $admin = superAdmin();

        expect($this->reader->orders($admin)->pluck('order_id')->sort()->values()->all())->toBe([$this->w['orderB'], $this->w['orderA']])
            ->and($this->reader->order($this->w['orderB'], $admin)?->state)->toBe(OrderState::AwaitingApproval);

        forceState($this->w['orderA'], 'shipped');
        expect($this->reader->order($this->w['orderA'], $admin)?->state)->toBe(OrderState::Shipped);
    });

    it('returns only contract A to a staff member limited to A, and nothing of B by id', function () {
        $staff = limitedStaff(['ViewAny:OrderDetail'], [$this->w['a']['contract']]);

        expect($this->reader->orders($staff)->pluck('order_id')->all())->toBe([$this->w['orderA']])
            ->and($this->reader->order($this->w['orderB'], $staff))->toBeNull()
            ->and($this->reader->order($this->w['orderA'], $staff))->not->toBeNull()
            ->and($this->reader->memberships($staff)->pluck('contract_id')->unique()->all())->toBe([$this->w['a']['contract']->id])
            ->and($this->reader->membership($this->w['b']['eastUser']->id, $staff))->toBeNull()
            ->and($this->reader->membership($this->w['a']['eastUser']->id, $staff))->not->toBeNull();
    });

    it('returns nothing to a limited staff member with no contracts, to nobody signed in and to a deactivated person', function () {
        $none = limitedStaff(['ViewAny:OrderDetail']);
        $gone = limitedStaff(['ViewAny:OrderDetail'], [$this->w['a']['contract']], ['deactivated_at' => now()]);

        expect($this->reader->orders($none)->count())->toBe(0)->and($this->reader->memberships($none)->count())->toBe(0)
            ->and($this->reader->orders()->count())->toBe(0)
            ->and($this->reader->orders($gone)->count())->toBe(0);

        signedIn($none);
        expect($this->reader->orders()->count())->toBe(0);
    });

    it('reads the signed-in staff member by default', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->w['b']['contract']]));

        expect($this->reader->orders()->pluck('order_id')->all())->toBe([$this->w['orderB']]);
    });

    it('loads the people, contract and version without running a query per order', function () {
        $admin = superAdmin();
        DB::enableQueryLog();
        $rows = $this->reader->orders($admin)->get();
        $rows->each(fn ($order) => [$order->contract->name, $order->buyer->user->name, $order->wearer->user->name, $order->version->snapshot, $order->lines->count()]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($rows)->toHaveCount(2)->and($queries)->toBeLessThanOrEqual(9); // one more constant query: the employer lines with cancelled units, for the billable amount
    });

    it('fails closed for a relation the reader does not list, instead of reading another contract', function () {
        $order = $this->reader->order($this->w['orderA'], superAdmin());
        app(ContractContext::class)->clear();

        expect(fn () => $order->approvals()->get())->toThrow(MissingContractContext::class)
            ->and(OrderApproval::query()->count(...))->toThrow(MissingContractContext::class);
    });
});

describe('billable from', function () {
    beforeEach(fn () => $this->c = orderWorld(allowance: 10, legacy: true));

    it('is the delivery date plus 14 days when the order’s version says 14', function () {
        $order = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 14));
        deliverOrder($order, $this->c['contract'], '2027-03-01 02:00:00');

        $billable = BillableFrom::of($this->reader->order($order, superAdmin()));
        // 02:00 UTC on 1 March is 1pm in Sydney (daylight saving).
        expect($billable->cycleDays)->toBe(14)->and($billable->deliveredAt?->format('Y-m-d H:i'))->toBe('2027-03-01 13:00')
            ->and($billable->date()?->toDateString())->toBe('2027-03-15')->and($billable->label())->toBe('15 Mar 2027');
    });

    it('is the delivery date plus 30 days when the order’s version says 30, counted in Sydney time', function () {
        $order = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 30));
        deliverOrder($order, $this->c['contract'], '2027-03-01 16:00:00'); // 3am on 2 March in Sydney

        $billable = BillableFrom::of($this->reader->order($order, superAdmin()));

        expect($billable->date()?->toDateString())->toBe('2027-04-01')->and($billable->deliveredLabel())->toBe('2 Mar 2027, 3:00am');
    });

    it('keeps the cycle the order was placed under when the contract changes later', function () {
        $order = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 14));
        inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 30));
        deliverOrder($order, $this->c['contract']);

        expect(BillableFrom::of($this->reader->order($order, superAdmin()))->cycleDays)->toBe(14);
    });

    it('says “Cycle not set” when the version has no cycle, and shows nothing before delivery', function () {
        $order = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, null));
        $before = BillableFrom::of($this->reader->order($order, superAdmin()));
        deliverOrder($order, $this->c['contract']);
        $after = BillableFrom::of($this->reader->order($order, superAdmin()));

        expect($before->label())->toBe('')->and($before->date())->toBeNull()
            ->and($after->label())->toBe('Cycle not set')->and($after->date())->toBeNull();
    });

    it('ignores the old frequency setting and any cycle that is not 14 or 30', function () {
        expect(BillableFrom::cycleIn(['parts' => ['invoices' => [['type' => 'invoice_schedule', 'data' => ['frequency' => 'monthly']]]]]))->toBeNull()
            ->and(BillableFrom::cycleIn(['parts' => ['invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 21]]]]]))->toBeNull()
            ->and(BillableFrom::cycleIn(['parts' => ['invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14]]]]]))->toBe(14)
            ->and(BillableFrom::cycleIn(null))->toBeNull();
    });

    it('takes the earliest delivered row and leaves card-paid items out of the bill', function () {
        $card = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 14));
        $employerOnly = inContract($this->c['contract'], fn () => orderUnderCycle($this->c, 14, paidByCard: false));
        deliverOrder($card, $this->c['contract']);
        deliverOrder($employerOnly, $this->c['contract']);

        $first = $this->reader->order($card, superAdmin());
        // A second, later delivered row (a replayed event) does not move the date.
        DB::table('order_state_changes')->insert([
            'contract_id' => $first->contract_id, 'order_id' => $card, 'from_state' => 'shipped', 'to_state' => 'delivered',
            'actor_type' => 'system', 'actor_label' => 'replay', 'created_at' => '2028-01-01 00:00:00',
        ]);
        $first = $this->reader->order($card, superAdmin());

        expect(BillableFrom::of($first)->deliveredAt?->toDateString())->toBe('2027-03-01')
            ->and($first->card_total_cents)->toBeGreaterThan(0)
            ->and(BillableFrom::of($first)->employerCents)->toBe($first->employer_total_cents)
            ->and(BillableFrom::of($this->reader->order($employerOnly, superAdmin()))->cardCents)->toBe(0);

        // An order with nothing for the employer to pay has nothing to bill.
        $nothing = new BillableFrom(now()->toImmutable(), 14, 0, 1100);
        expect($nothing->label())->toBe('Nothing to bill')->and($nothing->date())->toBeNull();
    });
});
