<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRequests;
use App\Allowances\Allowances;
use App\Models\AllowanceAdjustmentRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

/*
 * Decisions 6 and 8 (B4a): where each person pays for everything by card, the allowance is not in
 * use, so a request to cover a card item with it, and the staff cover itself, are refused. The
 * order's own pinned version decides, not today's.
 */

beforeEach(function () {
    $this->setUpWorld = function (array $whoPays) {
        $this->w = shopWorld($whoPays, allowance: 2);
        $this->admin = allowanceAdmin($this->w);
        $this->staff = signedIn(staffWith(['Adjust:Allowance']));
        // The person buys 3 tops: on an allowance contract 2 are funded and the 3rd is paid by card; on a person contract all 3 are.
        placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 3);
        $this->cardLine = (int) DB::table('lunar_order_lines')->where('line_type', 'product')->where('payer', 'employee')->value('id');
        DB::table('order_details')->update(['card_paid_at' => now()]); // paid, so a cover can refund the card
        $this->ask = function () {
            actAs($this->admin);

            return app(AllowanceRequests::class)->request($this->w['eastUser'], $this->w['group']->id, 1, 'Extra top approved', $this->cardLine, $this->admin);
        };
        $this->cover = fn () => app(Allowances::class)->cover($this->cardLine, 1, 'Approved by client HR by phone', $this->staff);
    };
});

it('refuses a request to cover a card item, and the cover itself, on a person-pays contract', function () {
    ($this->setUpWorld)(['payer_model' => 'person', 'card_extras_allowed' => true]);
    $before = allowanceData();

    expect(fn () => ($this->ask)())->toThrow(AllowanceRefused::class, 'pay for everything by card')
        ->and(AllowanceAdjustmentRequest::query()->count())->toBe(0)
        ->and(fn () => ($this->cover)())->toThrow(AllowanceRefused::class, 'pay for everything by card')
        ->and(allowanceData())->toBe($before);
});

it('allows both on an allowance contract', function () {
    ($this->setUpWorld)(['payer_model' => 'allowance', 'card_extras_allowed' => true]);
    $request = ($this->ask)();
    app(AllowanceRequests::class)->approve($request, $this->staff);

    expect($request->fresh()->status)->toBe(AllowanceAdjustmentRequest::APPROVED)
        ->and(($this->cover)())->toHaveCount(1);
});

it('judges by the order’s pinned version: a later person contract does not close an older order', function () {
    ($this->setUpWorld)(['payer_model' => 'allowance', 'card_extras_allowed' => true]);
    publishContractVersion(orderRuleParts(['payer_model' => 'person', 'card_extras_allowed' => true], ['mode' => 'none']));

    $request = ($this->ask)();
    app(AllowanceRequests::class)->approve($request, $this->staff);

    expect(($this->cover)())->toHaveCount(1);
});

it('judges by the order’s pinned version: a later allowance contract does not open an older person order', function () {
    ($this->setUpWorld)(['payer_model' => 'person', 'card_extras_allowed' => true]);
    publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'none']));

    expect(fn () => ($this->ask)())->toThrow(AllowanceRefused::class)
        ->and(fn () => ($this->cover)())->toThrow(AllowanceRefused::class);
});

it('treats an order with no saved terms as the live version does, in a request', function () {
    ($this->setUpWorld)(['payer_model' => 'person', 'card_extras_allowed' => true]);
    // Real orders always have saved terms (the database refuses removing them), so only a stubbed order has none.
    $order = lunarOrder();
    StubOrderLines::line($this->w['contract']->id, $this->w['eastUser']->id, $this->w['tops']->product_id, 1, ['paid_by_card' => true, 'payer' => 'employee', 'unit_cents' => 1100], $order->id);
    $line = (int) DB::table('lunar_order_lines')->where('order_id', $order->id)->value('id');
    $ask = function () use ($line) {
        actAs($this->admin);

        return app(AllowanceRequests::class)->request($this->w['eastUser'], $this->w['group']->id, 1, 'Extra top approved', $line, $this->admin);
    };

    expect($ask)->toThrow(AllowanceRefused::class, 'pay for everything by card')
        ->and(AllowanceAdjustmentRequest::query()->count())->toBe(0);

    publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'none']));

    expect($ask()->status)->toBe(AllowanceAdjustmentRequest::PENDING);
});
