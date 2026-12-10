<?php

use App\Enums\ContractStatus;
use App\Enums\RefundStatus;
use App\Filament\Staff\Widgets\StaffHomeTiles;
use App\Lunar\LockedDashboard;
use App\Reports\StaffReportReader;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Task 11B: the staff home tiles. Counts come from StaffReportReader, limited to the contracts the person
 * may see, and a tile shows only to someone who holds the permission for the page it links to.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

describe('the dashboard', function () {
    it('shows our home tiles and none of Lunar’s own widgets', function () {
        expect((new LockedDashboard)->getWidgets(['Lunar\Something']))->toBe([StaffHomeTiles::class]);

        signedIn(superAdmin());
        $this->get('/admin')->assertOk()->assertSee('Waiting for our approval')->assertDontSee('Average order value');
    });

    it('shows each tile only to someone who holds the permission for the page it links to (both directions)', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));
        Livewire::test(StaffHomeTiles::class)->assertSee('Waiting for our approval')->assertSee('Orders this week')->assertDontSee('Contracts ending within 60 days');

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        Livewire::test(StaffHomeTiles::class)->assertSee('Contracts ending within 60 days')->assertDontSee('Waiting for our approval');

        $this->flushSession();
        signedIn(staffWith(['View:Reports', 'Approve:Order']));
        expect(StaffHomeTiles::canView())->toBeFalse();
        $this->get('/admin')->assertOk()->assertDontSee('Waiting for our approval')->assertDontSee('Contracts ending');

        $this->flushSession();
        signedIn(staffMember(mfa: false, roles: [roleWith(['ViewAny:OrderDetail'])->name]));
        expect(StaffHomeTiles::canView())->toBeFalse();
    });

    it('is not shown to a client user', function () {
        actAs($this->w['a']['owner']);

        expect($this->get('/admin')->status())->not->toBe(200);
    });

    it('links the approval and payment tiles to the orders desk with the status chosen', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));

        Livewire::test(StaffHomeTiles::class)->assertSeeHtml('order-desk?tableFilters%5Bstate%5D%5Bvalue%5D=awaiting_approval')
            ->assertSeeHtml('tableFilters%5Bstate%5D%5Bvalue%5D=awaiting_payment');
    });
});

describe('the counts', function () {
    it('counts orders waiting for our approval in the contracts the person may see', function () {
        $reader = app(StaffReportReader::class);

        expect($reader->awaitingApproval(superAdmin()))->toBe(2)
            ->and($reader->awaitingApproval(limitedStaff([], [$this->a])))->toBe(1)
            ->and($reader->awaitingApproval(limitedStaff([], [$this->b])))->toBe(1)
            ->and($reader->awaitingApproval(limitedStaff([])))->toBe(0);

        // A client's own approval step is not ours.
        DB::table('order_approvals')->where('contract_id', $this->b->id)->update(['kind' => 'client_admin', 'decision' => 'pending']);
        expect($reader->awaitingApproval(superAdmin()))->toBe(1);
    });

    it('counts orders waiting for payment for more than 24 hours', function () {
        forceState($this->w['orderA'], 'awaiting_payment');
        forceState($this->w['orderB'], 'awaiting_payment');
        DB::table('order_details')->where('order_id', $this->w['orderA'])->update(['submitted_at' => now()->subHours(25)]);
        DB::table('order_details')->where('order_id', $this->w['orderB'])->update(['submitted_at' => now()->subHours(23)]);
        $reader = app(StaffReportReader::class);

        expect($reader->awaitingPaymentOverDay(superAdmin()))->toBe(1)
            ->and($reader->awaitingPaymentOverDay(limitedStaff([], [$this->b])))->toBe(0)
            ->and($reader->awaitingPaymentOverDay(limitedStaff([], [$this->a])))->toBe(1);
    });

    it('counts orders in transit (sent to ShipStation or part shipped) in the contracts the person may see', function () {
        forceState($this->w['orderA'], 'sent_to_shipstation');
        forceState($this->w['orderB'], 'partially_shipped');
        $reader = app(StaffReportReader::class);

        expect($reader->inTransit(superAdmin()))->toBe(2)
            ->and($reader->inTransit(limitedStaff([], [$this->a])))->toBe(1)
            ->and($reader->inTransit(limitedStaff([])))->toBe(0);

        forceState($this->w['orderB'], 'shipped');
        expect($reader->inTransit(superAdmin()))->toBe(1);

        signedIn(staffWith(['ViewAny:OrderDetail']));
        Livewire::test(StaffHomeTiles::class)->assertSee('In transit');
    });

    it('counts failed refunds that nobody has repaid', function () {
        refundOn($this->a, $this->w['orderA'], 100, RefundStatus::Failed);
        refundOn($this->b, $this->w['orderB'], 100, RefundStatus::Failed);
        $repaid = refundOn($this->b, $this->w['orderB'], 50, RefundStatus::Failed);
        DB::table('refund_requests')->where('id', $repaid->id)->update(['alternative_refund_recorded_at' => now(), 'alternative_refund_reference' => 'bank-1']);
        refundOn($this->a, $this->w['orderA'], 40, RefundStatus::Done);
        $reader = app(StaffReportReader::class);

        expect($reader->failedRefundsNotRepaid(superAdmin()))->toBe(2)
            ->and($reader->failedRefundsNotRepaid(limitedStaff([], [$this->a])))->toBe(1)
            ->and($reader->failedRefundsNotRepaid(limitedStaff([])))->toBe(0);
    });

    it('counts orders today and this week by Sydney time', function () {
        $today = now('Australia/Sydney')->startOfDay();
        DB::table('order_details')->where('order_id', $this->w['orderB'])->update(['submitted_at' => $today->copy()->subDays(8)->utc()]);
        $reader = app(StaffReportReader::class);

        expect($reader->ordersPlacedSince(superAdmin(), $today))->toBe(1)
            ->and($reader->ordersPlacedSince(superAdmin(), $today->copy()->subDays(9)))->toBe(2)
            ->and($reader->ordersPlacedSince(limitedStaff([], [$this->b]), $today->copy()->subDays(9)))->toBe(1)
            ->and($reader->ordersPlacedSince(limitedStaff([]), $today->copy()->subDays(9)))->toBe(0);
    });

    it('counts live contracts ending within 60 days, only those the person may see', function () {
        $soon = now('Australia/Sydney')->addDays(30)->toDateString();
        $later = now('Australia/Sydney')->addDays(90)->toDateString();
        $this->a->forceFill(['ends_on' => $soon, 'status' => ContractStatus::Live])->save();
        $this->b->forceFill(['ends_on' => $later, 'status' => ContractStatus::Live])->save();
        $reader = app(StaffReportReader::class);

        expect($reader->contractsEndingWithin(superAdmin(), 60))->toBe(1)
            ->and($reader->contractsEndingWithin(limitedStaff([], [$this->b]), 60))->toBe(0)
            ->and($reader->contractsEndingWithin(limitedStaff([], [$this->a]), 60))->toBe(1);

        $this->a->forceFill(['status' => ContractStatus::Ended])->save();
        expect($reader->contractsEndingWithin(superAdmin(), 60))->toBe(0);
    });

    it('shows a limited person only their contracts’ counts on the page', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->a]));
        $stats = (fn () => $this->getStats())->call(Livewire::test(StaffHomeTiles::class)->instance());

        expect($stats[0]->getValue())->toBe(1);
        signedIn(limitedStaff(['ViewAny:OrderDetail']));
        $none = (fn () => $this->getStats())->call(Livewire::test(StaffHomeTiles::class)->instance());
        expect($none[0]->getValue())->toBe(0);
    });
});

describe('speed', function () {
    it('stays within a small query budget', function () {
        signedIn(superAdmin());
        DB::enableQueryLog();
        Livewire::test(StaffHomeTiles::class);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBeLessThan(30);
    });
});
