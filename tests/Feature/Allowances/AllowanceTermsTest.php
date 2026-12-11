<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\Allowances;
use App\Allowances\AllowanceTerms;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Models\ContractVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

/*
 * Decision 2 (B4a): the contract version's `allowance` block is the one source for periods and for
 * the cover window. Periods follow the live version, the cover window follows the order's pinned one.
 */

beforeEach(function () {
    useStubOrderLines();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Australia/Sydney'));
});

function versionWith(array $block): ContractVersion
{
    return (new ContractVersion)->forceFill(['snapshot' => ['parts' => ['ordering' => [['type' => 'allowance', 'data' => $block]]], 'windows' => []]]);
}

it('uses the defaults when the contract has no allowance block or no live version', function () {
    $none = AllowanceTerms::of(null);
    $empty = AllowanceTerms::of((new ContractVersion)->forceFill(['snapshot' => ['parts' => [], 'windows' => []]]));

    expect([$none->resetBasis, $none->periodMonths, $none->anchorDate])->toBe(['anniversary', 12, null])
        ->and([$empty->resetBasis, $empty->periodMonths])->toBe(['anniversary', 12]);
});

it('reads the block and refuses a damaged one instead of guessing', function () {
    $terms = AllowanceTerms::of(versionWith(['period_months' => 18, 'reset_basis' => 'fixed_date', 'fixed_reset_date' => '2027-03-01', 'cover_days' => 30]));

    expect([$terms->resetBasis, $terms->periodMonths, $terms->anchorDate->toDateString()])->toBe(['fixed_date', 18, '2027-03-01']);

    foreach ([
        ['period_months' => 7, 'reset_basis' => 'anniversary'],
        ['period_months' => '12', 'reset_basis' => 'anniversary'],
        ['period_months' => 12, 'reset_basis' => 'weekly'],
        ['period_months' => 12, 'reset_basis' => 'fixed_date'],
        ['period_months' => 12, 'reset_basis' => 'fixed_date', 'fixed_reset_date' => 'soon'],
    ] as $damaged) {
        expect(fn () => AllowanceTerms::of(versionWith($damaged)))->toThrow(AllowanceRefused::class);
    }
});

it('starts a person’s allowance period from the live version, per contract', function () {
    $a = clientWorld();
    $product = contractProduct();
    allowanceGroup('Tops', [$product], [['kind' => 'starter', 'quantity' => 1]]);
    allowanceSettings(['reset_basis' => 'fixed_date', 'anchor_date' => '2026-07-01', 'period_months' => 18]);
    app(Allowances::class)->start($a['eastUser']);

    $b = clientWorld();
    $productB = contractProduct();
    allowanceGroup('Tops', [$productB], [['kind' => 'starter', 'quantity' => 1]]);
    app(Allowances::class)->start($b['eastUser']);

    $period = fn ($membership): array => DB::table('allowance_accounts')->where('membership_id', $membership->id)->get(['period_start', 'period_end'])->map(fn ($r): array => [$r->period_start, $r->period_end])->all();

    expect($period($a['eastUser']))->toBe([['2026-07-01', '2028-01-01']])
        ->and($period($b['eastUser'])[0][1])->toBe(CarbonImmutable::parse($period($b['eastUser'])[0][0])->addMonths(12)->toDateString());
});

describe('the cover window', function () {
    beforeEach(function () {
        $this->w = clientWorld();
        $this->product = contractProduct();
        $this->tops = allowanceGroup('Tops', [$this->product], [['kind' => 'replacement', 'quantity' => 1]]);
        $this->person = $this->w['eastUser'];
        $this->allowances = app(Allowances::class);
        $this->allowances->start($this->person);
        $this->staff = signedIn(staffWith(['Adjust:Allowance']));
        $this->allowances->adjust($this->person, $this->tops->id, 3, 'Extra tops approved', 'Client HR', null, $this->staff);
        // A card-paid, delivered line, placed under the live version (pinned), delivered 20 days ago.
        $this->placed = function (): int {
            actAs($this->person);
            $order = lunarOrder();
            app(ContractVersions::class)->pinOrder($order->id, []);
            $line = StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1, [
                'employer_funded' => false, 'paid_by_card' => true, 'shipped' => 1, 'delivered_on' => '2026-11-20',
            ], $order->id);
            signedIn($this->staff);

            return $line;
        };
    });

    it('is the pinned version’s, so a later, longer window does not reopen an order', function () {
        allowanceSettings(['cover_window_days' => 10]);
        $line = ($this->placed)();
        allowanceSettings(['cover_window_days' => 90]); // the live version now; the order keeps 10

        expect(fn () => $this->allowances->cover($line, 1, 'Approved by client HR by phone', $this->staff))
            ->toThrow(AllowanceRefused::class, 'more than 10 days ago');
    });

    it('is the pinned version’s, so a later, shorter window does not close an order', function () {
        allowanceSettings(['cover_window_days' => 90]);
        $line = ($this->placed)();
        allowanceSettings(['cover_window_days' => 10]);

        expect($this->allowances->cover($line, 1, 'Approved by client HR by phone', $this->staff))->toHaveCount(1);
    });

    it('is the one cover_days value the version’s windows carry', function () {
        allowanceSettings(['cover_window_days' => 45]);

        expect(TimeWindows::of(app(ContractVersions::class)->live())->all()['cover_days'])->toBe(45);
    });
});
