<?php

use App\Enums\RefundStatus;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Widgets\ContractHealth;
use App\Filament\Staff\Widgets\KpiCards;
use App\Filament\Staff\Widgets\NeedsAttention;
use App\Filament\Staff\Widgets\OrdersByContract;
use App\Filament\Staff\Widgets\RecentActivity;
use App\Filament\Staff\Widgets\SalesByContractChart;
use App\Filament\Staff\Widgets\StaffDashboardHeader;
use App\Filament\Staff\Widgets\TopProducts;
use App\Filament\Staff\Widgets\WhoPaid;
use App\Lunar\InitialsAvatarProvider;
use App\Lunar\LockedDashboard;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Models\ShipStationSyncState;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use App\Reports\StaffInboxReader;
use App\Reports\StaffReportReader;
use App\Support\ContractContext;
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
    $this->ordA = OrderDetail::query()->withoutGlobalScope(ContractScope::class)->where('order_id', $this->w['orderA'])->firstOrFail();
    $this->ordB = OrderDetail::query()->withoutGlobalScope(ContractScope::class)->where('order_id', $this->w['orderB'])->firstOrFail();
    usePanel('lunar');
});

function approveBoth($test): void
{
    forceState($test->w['orderA'], 'approved');
    forceState($test->w['orderB'], 'approved');
}

function dashboardPerms(): array
{
    return ['ViewAny:OrderDetail', 'Approve:Order', 'ViewAny:OrderReturn', 'ViewAny:Invoice', 'ViewAny:Contract'];
}

describe('the dashboard', function () {
    it('shows our widgets and none of Lunar’s own', function () {
        expect((new LockedDashboard)->getWidgets(['Lunar\Something']))->toBe([
            StaffDashboardHeader::class, KpiCards::class, NeedsAttention::class, SalesByContractChart::class, ContractHealth::class, RecentActivity::class, OrdersByContract::class, WhoPaid::class, TopProducts::class,
        ]);

        signedIn(superAdmin());
        $this->get('/admin/dashboard')->assertOk()->assertSee('Needs attention')->assertSee('Approvals waiting')->assertDontSee('New vs returning');
    });

    it('shows each tile only to someone who may open its page (both directions)', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));
        Livewire::test(NeedsAttention::class)->assertSee('Ready to send to ShipStation')->assertDontSee('Approvals waiting')->assertDontSee('Failed refunds not repaid')->assertDontSee('Invoices overdue')->assertDontSee('ShipStation errors');

        $this->flushSession();
        signedIn(staffWith(['Approve:Order', 'ViewAny:Invoice']));
        Livewire::test(NeedsAttention::class)->assertSee('Approvals waiting')->assertDontSee('Ready to send to ShipStation');

        $this->flushSession();
        signedIn(staffWith(['View:Reports']));
        expect(NeedsAttention::canView())->toBeFalse()->and(KpiCards::canView())->toBeFalse()->and(SalesByContractChart::canView())->toBeFalse();

        $this->flushSession();
        signedIn(staffMember(mfa: false, roles: [roleWith(['ViewAny:OrderDetail'])->name]));
        expect(NeedsAttention::canView())->toBeFalse();
    });

    it('is not shown to a client user', function () {
        actAs($this->w['a']['owner']);

        $this->get('/admin')->assertOk()->assertSee('Use your Southern Uniforms work account.')->assertDontSee('Good morning')->assertDontSee('Good afternoon')->assertDontSee('Good evening');
    });
});

describe('two clients: staff limited to contract A', function () {
    it('counts the waiting work, and only contract A’s, for limited staff; a super admin sees both', function () {
        $period = DashboardPeriod::from('30d');
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        expect(app(StaffDashboardFigures::class)->attention($period)['us'])->toBe(1);

        Cache::flush();
        signedIn(superAdmin());
        expect(app(StaffDashboardFigures::class)->attention($period)['us'])->toBe(2);
    });

    it('totals, charts and lists only contract A, and a super admin sees both', function () {
        approveBoth($this);
        $figures = app(StaffDashboardFigures::class);
        $period = DashboardPeriod::from('30d');

        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $kpis = $figures->kpis($period);
        expect($kpis['orders']['count'])->toBe(1);
        Livewire::test(OrdersByContract::class)->assertSee($this->a->name)->assertDontSee($this->b->name);
        expect(array_column($figures->salesByContract($period)['datasets'], 'label'))->toBe([$this->a->name]);

        signedIn(superAdmin());
        expect($figures->kpis($period)['orders']['count'])->toBe(2)
            ->and(array_column($figures->salesByContract($period)['datasets'], 'label'))->toContain($this->a->name, $this->b->name)
            ->and($figures->kpis($period)['sales']['cents'])->toBeGreaterThan($kpis['sales']['cents']);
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

        expect(DashboardPeriod::from('30d', null, null, $this->b->slug)->contractId)->toBeNull()
            ->and(DashboardPeriod::from('30d', null, null, $this->a->slug)->contractId)->toBe($this->a->id);

        Livewire::withQueryParams(['contract' => $this->b->slug])->test(OrdersByContract::class)->assertDontSee($this->b->name);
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
        $html = Livewire::withQueryParams(['contract' => $this->a->slug])->test(NeedsAttention::class)->html();

        expect($html)->toContain(urlencode('tab').'=us')
            ->and($html)->toContain(str_replace('&', '&amp;', OrderApprovalsPage::getUrl().'?tab=us'))
            ->and($html)->toContain('tableFilters%5Bcontract%5D%5Bvalue%5D='.$this->a->id)
            ->and($html)->toContain('tab=to_ship')->toContain('tab=payment_failed')->toContain('tab=to_inspect');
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
        approveBoth($this);
        DB::table('order_details')->where('order_id', $this->w['orderB'])->update(['created_at' => now()->subDays(45)]);
        $kpis = app(StaffDashboardFigures::class)->kpis(DashboardPeriod::from('30d'));

        expect($kpis['orders']['count'])->toBe(1)->and($kpis['orders']['change'])->toBe(0.0);
    });
});

describe('net sales follow the spend report', function () {
    it('equals the spend report total for the same contracts and period, refunds included', function () {
        approveBoth($this);
        signedIn(superAdmin());
        $period = DashboardPeriod::from('30d');
        $reports = app(StaffReportReader::class);
        $sum = fn () => array_sum(array_map(fn (array $row): int => $row['employer_cents'] + $row['card_cents'], $reports->spend(superAdmin(), null, now('Australia/Sydney')->subDays(29), now('Australia/Sydney'))));
        $before = app(StaffDashboardFigures::class)->kpis($period)['sales'];

        expect($before['gross_cents'])->toBe($sum())->and($before['gross_cents'])->toBeGreaterThan(0)->and($before['cents'])->toBeLessThan($before['gross_cents']);

        refundOn($this->a, $this->w['orderA'], 500, RefundStatus::Done);
        $after = app(StaffDashboardFigures::class)->kpis($period)['sales'];

        expect($after['gross_cents'])->toBe($sum())->toBe($before['gross_cents'] - 500)->and($after['cents'])->toBeLessThan($before['cents']);
    });

    it('leaves out orders that are not going ahead', function () {
        signedIn(superAdmin());

        expect(app(StaffDashboardFigures::class)->kpis(DashboardPeriod::from('30d'))['orders']['count'])->toBe(0);
    });

    it('splits who paid from the same rows, and limits it to contract A', function () {
        approveBoth($this);
        $period = DashboardPeriod::from('30d');
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $a = app(StaffDashboardFigures::class)->whoPaid($period);
        Livewire::test(WhoPaid::class)->assertSee('Company account')->assertSee('Allowance')->assertSee('Staff card');

        signedIn(superAdmin());
        $both = app(StaffDashboardFigures::class)->whoPaid($period);

        expect($a['card'])->toBeGreaterThan(0)->and($both['card'])->toBe($a['card'] * 2)->and($both['company'] + $both['allowance'])->toBeGreaterThan($a['company'] + $a['allowance']);
    });
});

describe('failed refunds and the query budget', function () {
    it('shows failed refunds not repaid as a tile that opens the matching list, limited to the contracts the person may see', function () {
        refundOn($this->a, $this->w['orderA'], 100, RefundStatus::Failed);
        refundOn($this->b, $this->w['orderB'], 100, RefundStatus::Failed);

        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $period = DashboardPeriod::from('30d');
        expect(app(StaffDashboardFigures::class)->attention($period)['refunds_failed'])->toBe(1);
        Livewire::test(NeedsAttention::class)->assertSee('Failed refunds not repaid')->assertSeeHtml('tab=refund_failed');
        Livewire::withQueryParams(['tab' => 'refund_failed'])->test(OrdersDesk::class)->assertCanSeeTableRecords([$this->ordA])->assertCanNotSeeTableRecords([$this->ordB]);

        Cache::flush();
        signedIn(superAdmin());
        expect(app(StaffDashboardFigures::class)->attention($period)['refunds_failed'])->toBe(2);
    });

    it('shows overdue invoices and ShipStation errors only when there are some, only to staff who may open the page, and counts them in the greeting', function () {
        businessDetails();
        $invoice = invoiceWorld(14);
        asStaffSend(draftFor($invoice));
        app(ContractContext::class)->clear();
        ShipStationSyncState::shipments()->forceFill(['last_error' => 'The check timed out'])->save();
        $this->travelTo(now()->addDays(40));

        signedIn(superAdmin());
        $counts = app(StaffDashboardFigures::class)->attention(DashboardPeriod::from('30d'));
        expect($counts['invoices_overdue'])->toBeGreaterThan(0)->and($counts['shipstation_errors'])->toBe(1);
        Livewire::test(NeedsAttention::class)->assertSee('Invoices overdue')->assertSeeHtml('tab=overdue')->assertSee('ShipStation errors');
        $shown = array_sum(array_column(Livewire::test(NeedsAttention::class)->viewData('tiles'), 'count'));
        Livewire::test(StaffDashboardHeader::class)->assertSee($shown.' things need someone today');

        $this->flushSession();
        Cache::flush();
        signedIn(staffWith(['ViewAny:OrderDetail']));
        Livewire::test(NeedsAttention::class)->assertSee('Ready to send to ShipStation')->assertDontSee('Invoices overdue')->assertDontSee('ShipStation errors');
    });

    it('counts orders, not refunds: one order with two failed refunds is one tile and one row', function () {
        refundOn($this->a, $this->w['orderA'], 100, RefundStatus::Failed);
        refundOn($this->a, $this->w['orderA'], 50, RefundStatus::Failed);
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));

        expect(app(StaffDashboardFigures::class)->attention(DashboardPeriod::from('30d'))['refunds_failed'])->toBe(1);
        Livewire::withQueryParams(['tab' => 'refund_failed'])->test(OrdersDesk::class)->assertCountTableRecords(1);
    });

    it('names variants and orders in recent activity by SKU and number, within the person’s contracts', function () {
        signedIn(limitedStaff([...dashboardPerms(), 'ViewAny:Audit'], [$this->a]));
        $texts = collect(app(StaffDashboardFigures::class)->recentActivity(DashboardPeriod::from('30d'), null, 200))->pluck('text');

        expect($texts->filter(fn (string $text): bool => str_contains($text, 'product variant ') || str_contains($text, 'order #')))->not->toBeEmpty()
            ->and($texts->filter(fn (string $text): bool => str_contains($text, 'product variant #')))->toBeEmpty();
    });

    it('names records in plain words and shows dates as DD/MM/YYYY', function () {
        signedIn(superAdmin());
        $header = Livewire::test(StaffDashboardHeader::class)->html();

        expect(DashboardPeriod::from('7d')->label())->toMatch('#^\d{2}/\d{2}/\d{4} to \d{2}/\d{2}/\d{4}$#')
            ->and($header)->toContain('classList.add(\'hidden\')');
        $labels = app(StaffDashboardFigures::class)->salesByContract(DashboardPeriod::from('7d'))['labels'];
        expect($labels[0])->toMatch('#^\d{2}/\d{2}$#');
    });

    it('stays within a bounded number of queries for the whole dashboard', function () {
        approveBoth($this);
        signedIn(superAdmin());
        DB::enableQueryLog();
        foreach ([StaffDashboardHeader::class, KpiCards::class, NeedsAttention::class, SalesByContractChart::class, ContractHealth::class, OrdersByContract::class, WhoPaid::class, TopProducts::class, RecentActivity::class] as $widget) {
            Livewire::test($widget);
        }
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBeLessThan(250);
    });
});

describe('top products, recent activity and contract health', function () {
    it('lists the most ordered products, and none from contract B for staff limited to A', function () {
        approveBoth($this);
        $period = DashboardPeriod::from('30d');
        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $a = app(StaffDashboardFigures::class)->topProducts($period);
        signedIn(superAdmin());
        $both = app(StaffDashboardFigures::class)->topProducts($period);

        expect($a)->not->toBe([])->and(array_sum(array_column($both, 'units')))->toBe(array_sum(array_column($a, 'units')) * 2);

        signedIn(limitedStaff(dashboardPerms()));
        expect(app(StaffDashboardFigures::class)->topProducts($period))->toBe([]);
        Livewire::test(TopProducts::class)->assertSee('No products ordered');
    });

    it('shows recent activity as sentences, only from the contracts the person may see', function () {
        approveBoth($this);
        expect(DB::table('audits')->where('contract_id', $this->b->id)->count())->toBeGreaterThan(0);
        signedIn(limitedStaff([...dashboardPerms(), 'ViewAny:Audit'], [$this->a]));
        $rows = app(StaffDashboardFigures::class)->recentActivity(DashboardPeriod::from('30d'));

        expect($rows)->not->toBe([])->and(collect($rows)->pluck('contract')->filter()->unique()->all())->toBe([$this->a->name]);

        signedIn(limitedStaff(dashboardPerms()));
        expect(app(StaffDashboardFigures::class)->recentActivity(DashboardPeriod::from('30d')))->toBe([]);
    });

    it('shows waiting and overdue counts only to someone with that area’s permission', function () {
        signedIn(limitedStaff(['ViewAny:Contract'], [$this->a]));
        $html = Livewire::test(ContractHealth::class)->assertSee($this->a->name)->assertDontSee($this->b->name)->html();
        expect($html)->not->toContain('>Waiting<')->not->toContain('>Orders<')->not->toContain('>Spend 30d<');

        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Contract', 'Approve:Order'], [$this->a]));
        $html = Livewire::test(ContractHealth::class)->html();
        expect($html)->toContain('>Waiting<')->not->toContain('>Orders<');

        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Contract', 'ViewAny:OrderDetail'], [$this->a]));
        $html = Livewire::test(ContractHealth::class)->html();
        expect($html)->not->toContain('>Waiting<')->toContain('>Orders<')->toContain('>Spend 30d<');
    });

    it('shows set-up progress from what the contract has', function () {
        signedIn(superAdmin());
        $row = collect(app(StaffDashboardFigures::class)->contractHealth(DashboardPeriod::from('30d')))->firstWhere('id', $this->a->id);

        expect($row['progress'])->toBeIn([25, 50, 75, 100])->and($row['progress'])->toBeGreaterThanOrEqual(50);
    });
});

/*
 * Figma fidelity pass: the day-by-day trend behind the sparklines and the sales chart, the "vs prior" figures,
 * refunds under the chart and the shell's brand block and initials avatar.
 */
describe('the trend behind the sparklines and the sales chart', function () {
    it('totals only contract A for staff limited to A, both for a super admin, nothing for staff with no contracts', function () {
        approveBoth($this);
        $period = DashboardPeriod::from('30d');
        $figures = app(StaffDashboardFigures::class);

        signedIn(limitedStaff(dashboardPerms(), [$this->a]));
        $a = $figures->trend($period);
        $kpisA = $figures->kpis($period);

        expect($a['dates'])->toHaveCount(30)->and($a['labels'])->toHaveCount(30)
            ->and(array_sum($a['orders']))->toBe($kpisA['orders']['count'])->toBe(1)
            ->and(abs(array_sum($a['sales']) - $kpisA['sales']['cents']))->toBeLessThanOrEqual(30)
            ->and(array_sum($a['sales']))->toBeGreaterThan(0);

        expect(array_sum(app(StaffDashboardFigures::class)->trend(DashboardPeriod::from('30d', null, null, $this->b->slug))['orders']))->toBe(1);

        $this->flushSession();
        signedIn(superAdmin());
        $both = $figures->trend($period);
        expect(array_sum($both['orders']))->toBe(2)->and(array_sum($both['sales']))->toBeGreaterThan(array_sum($a['sales']));

        $this->flushSession();
        signedIn(limitedStaff(dashboardPerms()));
        $none = $figures->trend($period);
        expect(array_sum($none['orders']))->toBe(0)->and(array_sum($none['sales']))->toBe(0);
    });

    it('buckets by month past about two months, with whole cents', function () {
        signedIn(superAdmin());
        $trend = app(StaffDashboardFigures::class)->trend(DashboardPeriod::from('fy'));

        expect($trend['dates'][0])->toMatch('#^\d{4}-\d{2}$#')
            ->and($trend['sales'])->each->toBeInt();
    });

    it('gives the previous range’s figures with the change, and the refunds already netted off', function () {
        approveBoth($this);
        signedIn(superAdmin());
        DB::table('order_details')->where('order_id', $this->w['orderB'])->update(['created_at' => now()->subDays(45)]);
        $kpis = app(StaffDashboardFigures::class)->kpis(DashboardPeriod::from('30d'));

        expect($kpis['orders']['previous'])->toBe(1)->and($kpis['sales']['previous_cents'])->toBeGreaterThan(0);

        refundOn($this->a, $this->w['orderA'], 500, RefundStatus::Done);
        expect(app(StaffDashboardFigures::class)->whoPaid(DashboardPeriod::from('30d'))['refunded'])->toBe(500);
    });

    it('draws the chart and sparklines as SVG with no chart script, and names the person in recent activity', function () {
        approveBoth($this);
        signedIn(superAdmin());

        $chart = Livewire::test(SalesByContractChart::class)->assertSee('Sales over time')->assertSee('Prior period')->assertSee('Refunds')->html();
        expect($chart)->toContain('<path d="M')->not->toContain('<canvas');

        Livewire::test(KpiCards::class)->assertSee('prior 30 days')->assertSeeHtml('<svg');

        $row = app(StaffDashboardFigures::class)->recentActivity(DashboardPeriod::from('30d'))[0];
        expect($row['text'])->toStartWith($row['actor']);
    });
});

describe('the shell', function () {
    it('shows the brand block and an initials avatar, never an outside avatar service', function () {
        signedIn(superAdmin(['first_name' => 'Priya', 'last_name' => 'Nair']));

        $this->get('/admin/dashboard')->assertOk()
            ->assertSee('Contract portal · Staff')
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertDontSee('gravatar.com', false);

        expect(InitialsAvatarProvider::initials('Priya  Nair'))->toBe('PN')
            ->and(InitialsAvatarProvider::initials('Cher'))->toBe('C')
            ->and(InitialsAvatarProvider::initials(''))->toBe('?');
    });
});
