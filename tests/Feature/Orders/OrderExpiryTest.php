<?php

use App\Enums\Payer;
use App\Exceptions\MissingContractContext;
use App\Jobs\ExpireOrders;
use App\Models\AllowanceEntry;
use App\Models\OrderApproval;
use App\Models\RefundRequest;
use App\Orders\CheckoutSessions;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSessions;

/*
 * The hourly expiry: approvals past their time, and orders stuck waiting for payment.
 */

function runExpiry(): void
{
    $contract = test()->w['contract'];
    ExpireOrders::dispatch($contract->id);
    expect(app(ContractContext::class)->has())->toBeFalse();
    app(ContractContext::class)->set($contract);
}

/** A card order waiting for payment, submitted $minutes ago. */
function stuckOrder(int $minutes): int
{
    $t = test();
    $t->travelTo(now()->subMinutes($minutes));
    $id = submitOrder($t->w['eastUser'], $t->w['eastUser'], [plannedLine($t->w['product'], 1, Payer::Employee)]);
    $t->travelBack();

    return $id;
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Australia/Sydney'));
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    FakeSessions::use();
});

it('is scheduled hourly, and queues one job for each running contract', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'orders:expire'));
    expect($event->expression)->toBe('0 * * * *');

    $other = clientWorld();
    app(ContractContext::class)->clear();
    Queue::fake();
    Artisan::call('orders:expire');

    Queue::assertPushed(ExpireOrders::class, 2);
    expect(fn () => (new ExpireOrders($this->w['contract']->id))->handle(app(OrderExits::class), app(OrderPayments::class), app(CheckoutSessions::class)))
        ->toThrow(MissingContractContext::class);
});

it('expires an order whose approval step ran out, and leaves the others', function () {
    $late = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $this->travelTo(now()->addDays(10));
    $fresh = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $this->travelTo(now()->addDays(5));

    runExpiry();

    expect(stateOf($late))->toBe('approval_expired')->and(stateOf($fresh))->toBe('awaiting_approval')
        ->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([1, 1, 0]);

    runExpiry();
    expect(stateOf($late))->toBe('approval_expired')->and(AllowanceEntry::query()->where('type', 'release')->count())->toBe(1);
});

it('refunds the card of an order that expires while waiting for approval', function () {
    $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 2, Payer::Employee)]);
    app(OrderPayments::class)->received($id);
    $this->travelTo(now()->addDays(15));

    runExpiry();

    expect(stateOf($id))->toBe('approval_expired')
        ->and(RefundRequest::query()->get()->map->only(['cause', 'amount_cents'])->all())->toBe([['cause' => 'exit:approval_expired', 'amount_cents' => 2200]]);
});

it('checks orders waiting more than 70 minutes with Stripe: paid ones are recorded, the rest expire', function () {
    $paid = stuckOrder(71);
    $abandoned = stuckOrder(80);
    $recent = stuckOrder(30);
    FakeSessions::$status = [$paid => 'paid', $abandoned => 'expired'];

    runExpiry();

    expect(stateOf($paid))->toBe('awaiting_approval')->and(orderOf($paid)->card_paid_at)->not->toBeNull()
        ->and(stateOf($abandoned))->toBe('payment_expired')
        ->and(stateOf($recent))->toBe('awaiting_payment')
        ->and(RefundRequest::query()->count())->toBe(0)
        ->and(FakeSessions::$expired)->toBe([$abandoned]);
});

it('settles an approval racing the expiry whichever comes first: the second sees the new state', function () {
    $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $staff = signedIn(staffWith(['Approve:Order']));

    // The approval commits first: the expiry that follows finds nothing to do.
    app(OrderApprovals::class)->approve($id, $staff);
    $this->travelTo(now()->addDays(15));
    runExpiry();
    expect(stateOf($id))->toBe('approved');

    // The expiry commits first: the approval that follows is refused.
    $this->travelBack();
    $second = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $this->travelTo(now()->addDays(15));
    runExpiry();
    expect(stateOf($second))->toBe('approval_expired')
        ->and(fn () => app(OrderApprovals::class)->approve($second, $staff))->toThrow(OrderRefused::class)
        ->and(stateOf($second))->toBe('approval_expired');
});

it('closes the open steps when an order ends, and still expires a real overdue order after more than a batch of ended ones', function () {
    $ended = [];
    for ($i = 0; $i < ExpireOrders::BATCH + 5; $i++) {
        $ended[] = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
    }
    foreach ($ended as $id) {
        app(OrderPayments::class)->received($id);
    }
    $staff = signedIn(staffWith(['Cancel:Order']));
    foreach ($ended as $id) {
        app(OrderExits::class)->cancel($id, $staff, 'Not needed');
    }

    // Every cancelled order's step is closed, not pending.
    expect(OrderApproval::query()->where('decision', 'pending')->count())->toBe(0)
        ->and(OrderApproval::query()->where('decision', 'closed')->count())->toBe(ExpireOrders::BATCH + 5);

    $real = submitOrder($this->w['westUser'], $this->w['westUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $this->travelTo(now()->addDays(15));
    runExpiry();

    expect(stateOf($real))->toBe('approval_expired');
});

it('closes steps that were still open when the approval expired, and a closed step can’t be decided', function () {
    $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    $this->travelTo(now()->addDays(15));
    app(OrderExits::class)->expireApproval($id);
    $step = OrderApproval::query()->where('order_id', $id)->sole();

    expect($step->decision)->toBe('closed')->and($step->decided_at)->not->toBeNull()
        ->and(dbRefuses(fn () => DB::table('order_approvals')->where('id', $step->id)->update(['decided_by_staff_id' => superAdmin()->id])))->toBeTrue();
});
