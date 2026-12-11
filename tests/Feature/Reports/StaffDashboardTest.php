<?php

use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Widgets\ContractHealth;
use App\Filament\Staff\Widgets\KpiCards;
use App\Filament\Staff\Widgets\LatestOrders;
use App\Filament\Staff\Widgets\NeedsAttention;
use App\Filament\Staff\Widgets\SalesByContractChart;
use App\Filament\Staff\Widgets\StaffDashboardHeader;
use App\Lunar\LockedDashboard;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use App\Reports\StaffInboxReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Redesign R2: the staff dashboard. Every tile, total and chart point reads through the staff readers, so staff
 * limited to contract A never see contract B in a count, a total, the chart or a list, and each tile opens the
 * list whose query it counted.
 */

beforeEach(function () {
    Cache::flush();
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

function dashboardPerms(): array
{
    return ['ViewAny:OrderDetail', 'Approve:Order', 'ViewAny:OrderReturn', 'ViewAny:Invoice', 'ViewAny:Contract'];
}

describe('the dashboard', function () {
    it('shows our widgets and none of Lunar’s own', function () {
        expect((new LockedDashboard)->getWidgets(['Lunar\Something']))->toBe([
            StaffDashboardHeader::class, KpiCards::class, NeedsAttention::class, SalesByContractChart::class, ContractHealth::class, LatestOrders::class,
        ]);

        signedIn(superAdmin());
        $this->get('/admin')->assertOk()->assertSee('Needs attention')->assertSee('Waiting for our approval')->assertDontSee('New vs returning');
    });

    it('shows each tile only to someone who may open its page (both directions)', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));
        Livewire::test(NeedsAttention::class)->assertSee('To ship')->assertDontSee('Waiting for our approval')->assertDontSee('Invoices overdue');

        $this->flushSession();
        signedIn(staffWith(['Approve:Order', 'ViewAny:Invoice']));
        Livewire::test(NeedsAttention::class)->assertSee('Waiting for our approval')->assertSee('Invoices overdue')->assertDontSee('To ship');

        $this->flushSession();
        signedIn(staffWith(['View:Reports']));
        expect(NeedsAttention::canView())->toBeFalse()->and(KpiCards::canView())->toBeFalse()->and(SalesByContractChart::canView())->toBeFalse();

        $this->flushSession();
        signedIn(staffMember(mfa: false, roles: [roleWith(['ViewAny:OrderDetail'])->name]));
        expect(NeedsAttention::canView())->toBeFalse();
    });

    it('is not shown to a client user', function () {
        actAs($this->w['a']['owner']);

        expect($this->get('/admin')->status())->not->toBe(200);
    });
});

describe('two clients: staff limited to contract A', function () {
    it('counts, totals and lists only contract A, and a super admin sees both', function () {
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $figures = app(StaffDashboardFigures::class);
        $period = DashboardPeriod::from('30d');

        expect($figures->attention($period)['us'])->toBe(1);

        $kpis = $figures->kpis($period);
        expect($kpis['orders']['count'])->toBe(1);

        Livewire::test(LatestOrders::class)->assertSee('#'.$this->w['orderA'])->assertDontSee('#'.$this->w['orderB']);
        $chart = $figures->salesByContract($period);
        expect(array_column($chart['datasets'], 'label'))->toBe([$this->a->name]);

        Cache::flush();
        signedIn(superAdmin());
        expect($figures->attention($period)['us'])->toBe(2)
            ->and($figures->kpis($period)['orders']['count'])->toBe(2)
            ->and(array_column($figures->salesByContract($period)['datasets'], 'label'))->toContain($this->a->name, $this->b->name);
        expect($figures->kpis($period)['sales']['cents'])->toBeGreaterThan($kpis['sales']['cents']);
    });

    it('shows nothing of any contract to staff with no contracts', function () {
        signedIn(limitedStaff(dashboardPerms()));
        $figures = app(StaffDashboardFigures::class);
        $period = DashboardPeriod::from('30d');

        expect($figures->attention($period)['us'])->toBe(0)
            ->and($figures->kpis($period)['sales']['cents'])->toBe(0)
            ->and($figures->salesByContract($period)['datasets'])->toBe([])
            ->and($figures->contractHealth($period))->toBe([]);
    });

    it('drops a contract filter the person may not see instead of widening or leaking', function () {
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));

        expect(DashboardPeriod::from('30d', null, null, (string) $this->b->id)->contractId)->toBeNull()
            ->and(DashboardPeriod::from('30d', null, null, (string) $this->a->id)->contractId)->toBe($this->a->id);

        Livewire::withQueryParams(['contract' => (string) $this->b->id])->test(LatestOrders::class)->assertDontSee('#'.$this->w['orderB']);
    });

    it('keeps cached counts apart for each person', function () {
        $period = DashboardPeriod::from('30d');
        signedIn(superAdmin());
        expect(app(StaffDashboardFigures::class)->attention($period)['us'])->toBe(2);

        $this->flushSession();
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        expect(app(StaffDashboardFigures::class)->attention($period)['us'])->toBe(1);
    });
});

describe('tiles and the lists they open', function () {
    it('links each tile to its page and saved view, with the contract carried over', function () {
        signedIn(superAdmin());
        $html = Livewire::withQueryParams(['contract' => (string) $this->a->id])->test(NeedsAttention::class)->html();

        expect($html)->toContain(urlencode('tab').'=us')
            ->and($html)->toContain(str_replace('&', '&amp;', OrderApprovalsPage::getUrl().'?tab=client'))
            ->and($html)->toContain('tableFilters%5Bcontract%5D%5Bvalue%5D='.$this->a->id)
            ->and($html)->toContain('tab=to_ship')->toContain('tab=overdue');
    });

    it('counts the same query the list shows, for every tile', function () {
        signedIn(superAdmin());
        forceState($this->w['orderB'], 'payment_expired');
        $inbox = app(StaffInboxReader::class);
        $figures = app(StaffDashboardFigures::class)->attention(DashboardPeriod::from('30d'));

        expect($figures['us'])->toBe($inbox->approvals('us')->count())->toBe(1)
            ->and($figures['payment_failed'])->toBe($inbox->orders('payment_failed')->count())->toBe(1);

        Livewire::withQueryParams(['tab' => 'us'])->test(OrderApprovalsPage::class)->assertCountTableRecords($figures['us']);
        Livewire::withQueryParams(['tab' => 'payment_failed'])->test(OrdersDesk::class)->assertCountTableRecords($figures['payment_failed']);
    });

    it('opens the saved view a tile names, even after another view was used (filters persist)', function () {
        signedIn(superAdmin());
        $page = Livewire::test(OrdersDesk::class)->call('setInboxTab', 'cancelled')->assertCountTableRecords(0);
        $page->call('setInboxTab', 'awaiting_approval')->assertCountTableRecords(2);
        $this->get(OrdersDesk::getUrl().'?tab=awaiting_approval&tableFilters[contract][value]=&tableSearch=')->assertOk()->assertSee('Awaiting approval');
    });
});

describe('filters are checked before any query', function () {
    it('turns bad input into the default range', function () {
        signedIn(superAdmin());

        foreach (['evil', ['x'], '', null, 'custom'] as $bad) {
            expect(DashboardPeriod::from($bad)->range)->toBe($bad === 'custom' ? DashboardPeriod::DEFAULT : (is_string($bad) && $bad !== '' && isset(DashboardPeriod::PRESETS[$bad]) ? $bad : DashboardPeriod::DEFAULT));
        }

        expect(DashboardPeriod::from('custom', '2026-13-45', '2026-01-01')->range)->toBe('30d')
            ->and(DashboardPeriod::from('custom', '2026-02-01', '2026-01-01')->range)->toBe('30d')
            ->and(DashboardPeriod::from('custom', '2020-01-01', '2026-01-01')->range)->toBe('30d')
            ->and(DashboardPeriod::from('custom', '2999-01-01', '2999-01-02')->range)->toBe('30d')
            ->and(DashboardPeriod::from('custom', '2026-01-01', '2026-01-10')->range)->toBe('custom')
            ->and(DashboardPeriod::from('7d')->days())->toBe(7)
            ->and(DashboardPeriod::from('7d', contract: 'x; drop table')->contractId)->toBeNull();
    });

    it('starts the financial year on 01/07 and works out the period before', function () {
        $this->travelTo(now('Australia/Sydney')->setDate(2027, 2, 10)->setTime(12, 0));
        $fy = DashboardPeriod::from('fy');

        expect($fy->from->format('d/m/Y'))->toBe('01/07/2026')
            ->and($fy->previous()->until->format('d/m/Y'))->toBe('30/06/2026');
    });

    it('measures the change against the range before it', function () {
        signedIn(superAdmin());
        DB::table('order_details')->where('order_id', $this->w['orderB'])->update(['submitted_at' => now()->subDays(45)]);
        $kpis = app(StaffDashboardFigures::class)->kpis(DashboardPeriod::from('30d'));

        expect($kpis['orders']['count'])->toBe(1)->and($kpis['orders']['change'])->toBe(0.0);
    });
});
