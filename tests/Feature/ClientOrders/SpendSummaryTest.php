<?php

use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\SpendSummary;
use App\Orders\SpendReport;
use App\Support\ContractContext;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = shopWorld();
    giveAddress($this->w['west']);
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_REPORTS]);
    $this->eastFunded = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 2);      // employer $22.00
    $this->eastMixed = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 1);       // card $11.00 (allowance used up)
    forceState($this->eastMixed->order_id, 'approved');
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
            ['month' => $month, 'branch' => 'East', 'orders' => 2, 'employer_cents' => 2200, 'card_cents' => 1100],
            ['month' => $month, 'branch' => 'West', 'orders' => 1, 'employer_cents' => 1100, 'card_cents' => 0],
        ]);
    });

    it('groups by month in Sydney time and filters by date', function () {
        DB::table('order_details')->where('order_id', $this->west->order_id)->update(['created_at' => '2026-10-31 14:30:00']); // 1 Nov, Sydney
        actAs($this->w['owner']);

        $rows = app(SpendReport::class)->rows($this->w['owner']);
        expect(array_column($rows, 'month'))->toBe(['2026-11', now('Australia/Sydney')->format('Y-m'), ])->and($rows[0]['branch'])->toBe('West');

        $onlyNov = app(SpendReport::class)->rows($this->w['owner'], Illuminate\Support\Carbon::parse('2026-11-01'), Illuminate\Support\Carbon::parse('2026-11-30'));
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
        expect($csv)->toContain('Month,Branch,Orders,"Employer paid"')->toContain(',East,2,22.00,11.00,33.00')->not->toContain('West');
    });

    it('keeps a branch name that starts like a formula from running in a spreadsheet', function () {
        $csv = SpendReport::csv([['month' => '2026-12', 'branch' => '=cmd|x', 'orders' => 1, 'employer_cents' => 100, 'card_cents' => 0]]);

        expect($csv)->toContain("'=cmd|x");
    });
});
