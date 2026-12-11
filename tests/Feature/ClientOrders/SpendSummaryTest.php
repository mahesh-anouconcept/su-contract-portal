<?php

use App\Allowances\Allowances;
use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\SpendSummary;
use App\Lunar\Models\OrderLine;
use App\Models\RefundRequest;
use App\Orders\OrderPayments;
use App\Orders\OrderViews;
use App\Orders\SpendReport;
use App\Reports\StaffReportReader;
use App\Support\ContractContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = shopWorld();
    giveAddress($this->w['west']);
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_REPORTS]);
    $this->eastFunded = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 2);      // employer $22.00
    $this->eastMixed = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 1);       // card $11.00 (allowance used up)
    app(OrderPayments::class)->received($this->eastMixed->order_id);
    $this->eastRejected = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['cap'], 1);
    forceState($this->eastRejected->order_id, 'rejected');
    $this->west = placeShopOrder($this->w['westUser'], $this->w['westUser'], $this->w['tops'], 1);            // employer $11.00
    $this->theirs = shopWorld();
    placeShopOrder($this->theirs['eastUser'], $this->theirs['eastUser'], $this->theirs['tops'], 1);
    app(ContractContext::class)->set($this->w['contract']);
});

describe('the spend summary', function () {
    it('totals what the employer and people paid by branch and month, for orders going ahead only', function () {
        actAs($this->w['owner']);
        $month = now('Australia/Sydney')->format('Y-m');
        $rows = app(SpendReport::class)->rows($this->w['owner']);

        expect($rows)->toBe([
            ['month' => $month, 'branch' => 'East', 'orders' => 2, 'company_cents' => 0, 'allowance_cents' => 2200, 'employer_cents' => 2200, 'card_cents' => 1100, 'refunded_cents' => 0],
            ['month' => $month, 'branch' => 'West', 'orders' => 1, 'company_cents' => 0, 'allowance_cents' => 1100, 'employer_cents' => 1100, 'card_cents' => 0, 'refunded_cents' => 0],
        ]);
    });

    it('includes the viewer’s own orders as well as those below them', function () {
        $own = placeShopOrder($this->w['eastAdmin'], $this->w['eastAdmin'], $this->w['cap'], 1);
        actAs($this->w['eastAdmin']);

        expect(app(OrderViews::class)->forReports($this->w['eastAdmin'])->pluck('order_id')->all())->toContain($own->order_id, $this->eastFunded->order_id)
            ->not->toContain($this->west->order_id);
    });

    it('ignores a date that is not a real date instead of failing', function () {
        actAs($this->w['owner']);

        Livewire::test(SpendSummary::class)->set('data.from', 'not-a-date')->set('data.until', '2026-02-31x')->assertOk();
    });

    it('groups by month in Sydney time and filters by date', function () {
        DB::table('order_details')->where('order_id', $this->west->order_id)->update(['created_at' => '2026-10-31 14:30:00']); // 1 Nov, Sydney
        actAs($this->w['owner']);

        $rows = app(SpendReport::class)->rows($this->w['owner']);
        expect(array_column($rows, 'month'))->toBe(['2026-11', now('Australia/Sydney')->format('Y-m')])->and($rows[0]['branch'])->toBe('West');

        $onlyNov = app(SpendReport::class)->rows($this->w['owner'], Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        expect($onlyNov)->toHaveCount(1)->and($onlyNov[0]['branch'])->toBe('West');
    });

    it('shows a branch admin their own branch and nothing sideways, upwards or from another contract', function () {
        actAs($this->w['eastAdmin']);
        expect(array_column(app(SpendReport::class)->rows($this->w['eastAdmin']), 'branch'))->toBe(['East']);

        Livewire::test(SpendSummary::class)->assertSee('East')->assertDontSee('West')->assertSee('$22.00');

        actAs($this->w['westAdmin']);
        expect(array_column(app(SpendReport::class)->rows($this->w['westAdmin']), 'branch'))->toBe(['West']);
    });

    it('is closed to people without “See reports”, and reports nothing for them', function () {
        foreach (['eastUser', 'westUser'] as $who) {
            actAs($this->w[$who]);
            Livewire::test(SpendSummary::class)->assertForbidden();
            expect(app(SpendReport::class)->rows($this->w[$who]))->toBe([]);
        }

        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]])->save();
        actAs($this->w['eastAdmin']);
        Livewire::test(SpendSummary::class)->assertForbidden();
    });

    it('downloads a CSV of exactly the rows shown, in dollars', function () {
        actAs($this->w['eastAdmin']);

        $page = Livewire::test(SpendSummary::class)->callAction('exportCsv');
        $page->assertFileDownloaded();

        $csv = SpendReport::csv(app(SpendReport::class)->rows($this->w['eastAdmin']));
        expect($csv)->toContain('Month,Branch,Orders,"Company account",Allowance,"Employee card"')
            ->toContain(',East,2,0.00,22.00,11.00,0.00,33.00')->not->toContain('West');
    });

    it('keeps a branch name that starts like a formula from running in a spreadsheet', function () {
        $csv = SpendReport::csv([['month' => '2026-12', 'branch' => '=cmd|x', 'orders' => 1, 'employer_cents' => 100, 'card_cents' => 0, 'refunded_cents' => 0]]);

        expect($csv)->toContain("'=cmd|x,1,1.00,0.00,0.00,0.00,1.00");
    });
});

describe('refunds', function () {
    it('moves a card-paid unit covered by the allowance into allowance spend', function () {
        $line = OrderLine::query()->where('order_id', $this->eastMixed->order_id)->where('payer', 'employee')->sole();
        $line->forceFill(['shipped' => 1])->save();
        forceState($this->eastMixed->order_id, 'delivered');
        $staff = signedIn(staffWith(['Adjust:Allowance']));
        $allowances = app(Allowances::class);
        $allowances->adjust($this->w['eastUser'], $this->w['group']->id, 1, 'Extra top approved', 'Client HR', null, $staff);
        $allowances->cover($line->id, 1, 'Approved by Client HR', $staff);
        $refund = RefundRequest::query()->where('order_line_id', $line->id)->sole();
        DB::table('refund_requests')->where('id', $refund->id)->update(['status' => 'done', 'stripe_refund_id' => 're_cover_for_report']);

        actAs($this->w['owner']);
        expect(app(SpendReport::class)->rows($this->w['owner'])[0])->toMatchArray([
            'branch' => 'East', 'employer_cents' => 3300, 'allowance_cents' => 3300, 'card_cents' => 0, 'refunded_cents' => 1100,
        ]);

        $allowances->returnUnit($line->id);
        $line->refresh()->forceFill(['returned' => 1])->save();

        expect(app(SpendReport::class)->rows($this->w['owner'])[0])->toMatchArray([
            'branch' => 'East', 'employer_cents' => 2200, 'allowance_cents' => 2200, 'card_cents' => 0, 'refunded_cents' => 1100,
        ]);
        $reader = app(StaffReportReader::class);
        $reporter = signedIn(limitedStaff(['View:Reports'], [$this->w['contract']]));
        expect($reader->spend($reporter, null)[0])->toMatchArray(['allowance_cents' => 2200, 'card_cents' => 0, 'refunded_cents' => 1100])
            ->and($reader->spend($reporter, $this->theirs['contract']->id))->toBe([]);
    });

    it('takes refunds off card spend, shows them in the CSV, and ignores refunds not yet done', function () {
        $line = OrderLine::query()->where('order_id', $this->eastMixed->order_id)->orderByDesc('total')->firstOrFail();
        $refund = fn (int $cents, string $cause, string $status, ?string $alternative = null): bool => DB::table('refund_requests')->insert([
            'contract_id' => $this->w['contract']->id, 'order_id' => $this->eastMixed->order_id, 'order_line_id' => $line->id, 'cause' => $cause,
            'amount_cents' => $cents, 'status' => $status, 'stripe_refund_id' => $status === 'done' ? 're_'.$cause : null, 'alternative_refund_recorded_at' => $alternative, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $refund(300, 'a', 'done');
        $refund(200, 'b', 'failed', now()->toDateTimeString()); // repaid another way
        $refund(100, 'c', 'pending');                            // not yet refunded
        $refund(50, 'd', 'failed');                              // failed, not repaid

        actAs($this->w['owner']);
        $rows = app(SpendReport::class)->rows($this->w['owner']);

        expect($rows[0])->toMatchArray(['branch' => 'East', 'employer_cents' => 2200, 'card_cents' => 600, 'refunded_cents' => 500]);

        $csv = SpendReport::csv($rows);
        expect(explode("\n", $csv)[0])->toContain('"Employee card",Refunded,Total')
            ->and($csv)->toContain('East,2,0.00,22.00,6.00,5.00,28.00');
    });
});
