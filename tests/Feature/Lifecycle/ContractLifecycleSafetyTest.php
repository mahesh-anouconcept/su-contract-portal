<?php

use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Models\AllowanceEntry;
use App\Models\Contract;
use App\Models\OrderDetail;
use App\Orders\Checkout;
use App\Orders\OrderApprovals;
use App\Orders\OrderingWindow;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

/*
 * Task G2: "End now" with real checkout orders. Stock and allowance go back exactly once, an order racing the
 * end is refused or cancelled, and an order that waited through the end can't be approved.
 */

beforeEach(function () {
    $this->travelTo(now('Australia/Sydney')->setDate(2026, 12, 10)->setTime(10, 0));
    $this->w = shopWorld(approvals: ['mode' => 'su'], legacy: true);
    $this->person = $this->w['eastUser'];
    $this->stockOf = fn (): int => (int) DB::table('lunar_product_variants')->where('id', $this->w['tops']->id)->value('stock');
});

it('gives the stock and the allowance back once when "End now" cancels an open order, however often the daily run repeats', function () {
    expect(DB::table('lunar_product_variants')->where('id', $this->w['tops']->id)->value('purchasable'))->toBe('in_stock');
    $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 2);

    expect(($this->stockOf)())->toBe(98)->and($order->state->value)->toBe('awaiting_approval');

    $reserved = AllowanceEntry::query()->where('type', 'reserve')->count();
    expect($reserved)->toBeGreaterThan(0)->and(lifecycleEndNow($this->w['contract']))->toBe(1);
    $releasedAtEnd = AllowanceEntry::query()->where('type', 'release')->count();
    lifecycleAdvance();
    lifecycleAdvance();

    // Every reservation is released exactly once: the repeated daily runs add nothing.
    expect(($this->stockOf)())->toBe(100)
        ->and(DB::table('stock_movements')->where('product_variant_id', $this->w['tops']->id)->count())->toBe(2)
        ->and(DB::table('stock_movements')->where('product_variant_id', $this->w['tops']->id)->orderByDesc('id')->value('new_quantity'))->toBe(100)
        ->and($releasedAtEnd)->toBe($reserved)
        ->and(AllowanceEntry::query()->where('type', 'release')->count())->toBe($releasedAtEnd)
        ->and(lifecycleStatusOf($this->w['contract']))->toBe('ended');
});

it('keeps cancelling the other open orders when one order fails to leave, and reports the failure', function () {
    Exceptions::fake();
    $first = placeShopOrder($this->person, $this->person, $this->w['tops'], 1);
    $second = placeShopOrder($this->person, $this->person, $this->w['tops'], 1);
    OrderDetail::saving(function (OrderDetail $order) use ($first): void {
        if ($order->order_id === $first->order_id && $order->isDirty('state')) {
            throw new RuntimeException('forced failure for one order');
        }
    });

    expect(lifecycleEndNow($this->w['contract']))->toBe(1)
        ->and(lifecycleStatusOf($this->w['contract']))->toBe('ended');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'forced failure for one order');

    expect(OrderDetail::query()->where('order_id', $second->order_id)->value('state'))->toBe(OrderState::Cancelled)
        ->and(OrderDetail::query()->where('order_id', $first->order_id)->value('state'))->toBe(OrderState::AwaitingApproval);
});

it('refuses an order placed after "End now", even when the request still holds a copy that says Live', function () {
    stockCart($this->person, $this->w['tops'], 1);
    actAs($this->person);
    $staleCopy = Contract::query()->findOrFail($this->w['contract']->id);
    lifecycleEndNow($this->w['contract']);
    app(ContractContext::class)->set($staleCopy); // the request began before the end, so its copy says Live

    expect($staleCopy->status)->toBe(ContractStatus::Live)
        ->and(fn () => app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid()))->toThrow(OrderRefused::class, OrderingWindow::ENDED)
        ->and(DB::table('order_details')->count())->toBe(0)
        ->and(($this->stockOf)())->toBe(100);
});

it('does not approve an order after the contract ended or was paused, and approves it again when it is live', function () {
    $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 1);
    $approver = staffWith(['Approve:Order']);
    $approve = fn () => inContract($this->w['contract'], fn () => asStaff($approver, fn () => app(OrderApprovals::class)->approve($order->order_id, $approver)));

    foreach ([ContractStatus::Ended, ContractStatus::Suspended] as $status) {
        Contract::query()->findOrFail($this->w['contract']->id)->forceFill(['status' => $status])->save();
        expect($approve)->toThrow(OrderRefused::class, 'isn’t taking orders');
        expect(DB::table('order_details')->where('order_id', $order->order_id)->value('state'))->toBe('awaiting_approval');
    }

    Contract::query()->findOrFail($this->w['contract']->id)->forceFill(['status' => ContractStatus::Ending])->save();
    $approve();

    expect(DB::table('order_details')->where('order_id', $order->order_id)->value('state'))->not->toBe('awaiting_approval');
});

it('still lets staff reject an order that waited through the end', function () {
    $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 1);
    Contract::query()->findOrFail($this->w['contract']->id)->forceFill(['status' => ContractStatus::Ended])->save();
    $approver = staffWith(['Approve:Order']);

    inContract($this->w['contract'], fn () => asStaff($approver, fn () => app(OrderApprovals::class)->reject($order->order_id, $approver, 'Contract ended')));

    expect(DB::table('order_details')->where('order_id', $order->order_id)->value('state'))->toBe('rejected');
});

it('takes the contract row before any membership row when an order is approved, and rejects without needing it', function () {
    $w = shopWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    $order = placeShopOrder($w['eastUser'], $w['eastUser'], $w['tops'], 1);
    actAs($w['owner']);

    $taken = locksTaken(fn () => app(OrderApprovals::class)->approve($order->order_id, $w['owner']));

    expectLockOrder($taken, ['contract', 'people', 'order']);
    expect($taken[0])->toBe('contract');

    // A rejection does not take the contract row, so it still works once the contract has ended.
    $second = placeShopOrder($w['eastUser'], $w['eastUser'], $w['topsM'], 1);
    Contract::query()->findOrFail($w['contract']->id)->forceFill(['status' => ContractStatus::Ended])->save();
    actAs($w['owner']);
    $takenOnReject = locksTaken(fn () => app(OrderApprovals::class)->reject($second->order_id, $w['owner'], 'Contract ended'));

    expect($takenOnReject)->not->toContain('contract')->and(DB::table('order_details')->where('order_id', $second->order_id)->value('state'))->toBe('rejected');
});
