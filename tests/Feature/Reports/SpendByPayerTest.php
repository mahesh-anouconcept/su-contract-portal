<?php

use App\Filament\Client\Pages\SpendSummary;
use App\Filament\Staff\Pages\StaffReports;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\RefundRequest;
use App\Orders\SpendReport;
use App\Reports\ClientFigures;
use App\Reports\ContractFigures;
use App\Reports\ReportsExport;
use App\Reports\StaffReportReader;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-14 12:00', 'Australia/Sydney'));
    $this->seed(DemoSeeder::class);
    $this->allowance = Contract::query()->where('name', 'Demo Allowance')->sole();
    $this->employee = Contract::query()->where('name', 'Demo Employee Pays')->sole();
    $this->november = Carbon::parse('2026-11-01');
    $this->endOfNovember = Carbon::parse('2026-11-30');
});

it('applies a December return to November spend for the original allowance and card payers', function () {
    $staff = signedIn(superAdmin());
    $reader = app(StaffReportReader::class);
    $staffRows = $reader->spend($staff, $this->allowance->id, $this->november, $this->endOfNovember);
    $clientRows = inContract($this->allowance, function (): array {
        $admin = actAs(Membership::query()->where('is_main_admin', true)->sole());
        $refund = RefundRequest::query()->sole();
        expect($refund->created_at->timezone('Australia/Sydney')->format('Y-m'))->toBe('2026-12');

        return app(SpendReport::class)->rows($admin, $this->november, $this->endOfNovember);
    });

    expect($staffRows)->toHaveCount(1)->and($clientRows)->toHaveCount(1);
    expect($staffRows[0])->toBe([...$clientRows[0], 'contract_id' => $this->allowance->id]);
    expect($clientRows[0])->toMatchArray([
        'month' => '2026-11', 'orders' => 1, 'employer_cents' => 2860, 'card_cents' => 1540, 'refunded_cents' => 1540,
    ])->and($clientRows[0])->toMatchArray(['company_cents' => 0, 'allowance_cents' => 2860]);

    $company = Contract::query()->where('name', 'Demo Employer Pays')->sole();
    $companyRows = $reader->spend($staff, $company->id, $this->november, $this->endOfNovember);
    expect(array_sum(array_column($companyRows, 'company_cents')))->toBe(8030)
        ->and(array_sum(array_column($companyRows, 'allowance_cents')))->toBe(0);
});

it('shows employee card spend in both views and keeps the allowance contract out', function () {
    usePanel('lunar');
    $staff = signedIn(limitedStaff(['View:Reports', 'Export:Reports'], [$this->employee]));
    $december = Carbon::parse('2026-12-01');
    $reader = app(StaffReportReader::class);

    expect($reader->spend($staff, $this->allowance->id, $this->november))->toBe([]);
    $rows = $reader->spend($staff, null, $december);
    expect(array_unique(array_column($rows, 'contract_id')))->toBe([$this->employee->id])
        ->and(array_sum(array_column($rows, 'orders')))->toBe(2)
        ->and(array_sum(array_column($rows, 'card_cents')))->toBe(8580);

    Livewire::test(StaffReports::class)->set('data.from', '2026-12-01')
        ->assertSee('Employee card')->assertSee('$85.80')->assertDontSee('Demo Allowance');

    $export = app(ReportsExport::class)->download($staff, 'spend', null, $december, null);
    expect($export->getCallback())->not->toBeNull();
    ob_start();
    $export->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain('"Employee card"', ',0.00,0.00,85.80,0.00,85.80')->not->toContain('Demo Allowance');

    usePanel('portal');
    inContract($this->employee, function () use ($december, $rows): void {
        $admin = actAs(Membership::query()->where('is_main_admin', true)->sole());
        $clientRows = app(SpendReport::class)->rows($admin, $december);
        expect($rows)->toBe(array_map(fn (array $row): array => [...$row, 'contract_id' => $this->employee->id], $clientRows));
        expect(app(ContractFigures::class)->forCurrentContract()['month']['card'])->toBe('$85.80');
        expect(app(ClientFigures::class)->for($admin)['tiles'])->toContain(['Paid by card this year', '$85.80']);

        Livewire::test(SpendSummary::class)->set('data.from', '2026-12-01')
            ->assertSee('Employee card')->assertSee('$85.80')->assertDontSee('Richmond branch');
    });
});
