<?php

use App\Enums\OrderState;
use App\Models\Audit;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Orders\OrderActor;
use App\Orders\OrderRefused;
use App\Orders\OrderStates;
use Illuminate\Support\Facades\DB;

/*
 * The state machine: only the plan's transitions (plus Task 16's two), everything else refused.
 */

const ALLOWED = [
    'draft>awaiting_payment', 'draft>awaiting_approval', 'draft>approved',
    'awaiting_payment>awaiting_approval', 'awaiting_payment>approved', 'awaiting_payment>payment_expired', 'awaiting_payment>cancelled',
    'awaiting_approval>approved', 'awaiting_approval>rejected', 'awaiting_approval>approval_expired', 'awaiting_approval>cancelled',
    'approved>sent_to_shipstation', 'approved>awaiting_approval', 'approved>cancelled',
    'sent_to_shipstation>partially_shipped', 'sent_to_shipstation>shipped', 'sent_to_shipstation>approved',
    'partially_shipped>shipped', 'partially_shipped>cancelled',
    'shipped>delivered',
];

beforeEach(function () {
    $this->w = orderWorld();
    $this->person = $this->w['eastUser'];
    $this->order = fn (): int => placeOrder($this->person, $this->person, [plannedLine($this->w['product'])]);
    $this->force = fn (int $id, OrderState $state) => forceState($id, $state->value);
    $this->system = OrderActor::system('test');
});

it('allows exactly the planned transitions and refuses every other pair', function () {
    $pairs = [];

    foreach (OrderState::cases() as $from) {
        foreach (OrderState::cases() as $to) {
            $pairs[] = [$from, $to];
        }
    }

    expect(count($pairs))->toBe(144);
    $allowed = 0;

    foreach ($pairs as [$from, $to]) {
        $id = ($this->order)();
        ($this->force)($id, $from);
        $before = orderData();
        $isAllowed = in_array($from->value.'>'.$to->value, ALLOWED, true);

        if ($isAllowed) {
            $allowed++;
            DB::transaction(fn () => app(OrderStates::class)->apply(app(OrderStates::class)->lock($id), $to, $this->system, 'test'));
            expect(stateOf($id))->toBe($to->value, "{$from->value} to {$to->value}");
        } else {
            expect(fn () => DB::transaction(fn () => app(OrderStates::class)->apply(app(OrderStates::class)->lock($id), $to, $this->system)))
                ->toThrow(OrderRefused::class);
            expect(orderData())->toBe($before, "{$from->value} to {$to->value} must change nothing");
        }
    }

    expect($allowed)->toBe(count(ALLOWED))
        ->and(OrderState::Delivered->allowedNext())->toBe([])
        ->and(collect(OrderState::cases())->filter->isSideExit()->map->value->values()->all())->toBe(['rejected', 'approval_expired', 'payment_expired', 'cancelled']);
});

it('keeps the database in step with the map: its trigger allows exactly the same 20 moves, and the state check knows every state', function () {
    foreach (OrderState::cases() as $from) {
        foreach (OrderState::cases() as $to) {
            $id = ($this->order)();
            ($this->force)($id, $from);
            $refused = dbRefuses(fn () => DB::table('order_details')->where('order_id', $id)->update(['state' => $to->value]));

            expect($refused)->toBe($from !== $to && ! in_array($from->value.'>'.$to->value, ALLOWED, true), "{$from->value} to {$to->value}");
        }
    }

    expect(dbRefuses(fn () => DB::table('order_details')->update(['state' => 'teleported'])))->toBeTrue();
});

it('writes one add-only log line per move, with who and why, and an audit', function () {
    $id = ($this->order)();
    ($this->force)($id, OrderState::Approved);
    $staff = superAdmin();

    DB::transaction(fn () => app(OrderStates::class)->apply(app(OrderStates::class)->lock($id), OrderState::SentToShipstation, OrderActor::staff($staff), 'Packed'));
    $log = OrderStateChange::query()->where('order_id', $id)->sole();

    expect($log->only(['from_state', 'to_state', 'actor_type', 'actor_id', 'reason']))->toBe([
        'from_state' => OrderState::Approved, 'to_state' => OrderState::SentToShipstation, 'actor_type' => 'staff', 'actor_id' => $staff->id, 'reason' => 'Packed',
    ]);

    $audit = Audit::query()->where('auditable_type', (new OrderDetail)->getMorphClass())->where('auditable_id', orderOf($id)->id)->latest('id')->first();
    expect($audit->old_values['state'])->toBe('approved')->and($audit->new_values['state'])->toBe('sent_to_shipstation')
        ->and(Audit::query()->where('auditable_type', $log->getMorphClass())->where('auditable_id', $log->id)->exists())->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('order_state_changes')->where('id', $log->id)->update(['reason' => 'x'])))->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('order_state_changes')->delete()))->toBeTrue()
        ->and(fn () => $log->forceFill(['reason' => 'x'])->save())->toThrow(LogicException::class);
});

describe('shipping moves reported by 14 and 16', function () {
    it('walks an order through the system moves and treats a repeat as a no-op', function () {
        $id = ($this->order)();
        ($this->force)($id, OrderState::Approved);
        $states = app(OrderStates::class);

        foreach ([OrderState::SentToShipstation, OrderState::Approved, OrderState::SentToShipstation, OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered] as $to) {
            expect($states->move($id, $to, $this->system))->toBeTrue()
                ->and($states->move($id, $to, $this->system))->toBeFalse();
        }

        expect(OrderStateChange::query()->where('order_id', $id)->count())->toBe(6);
    });

    it('refuses side exits, approval and payment moves, out-of-order moves and any actor but the system', function () {
        $id = ($this->order)();
        ($this->force)($id, OrderState::Approved);
        $states = app(OrderStates::class);

        foreach ([OrderState::Cancelled, OrderState::Rejected, OrderState::AwaitingApproval, OrderState::Delivered, OrderState::Draft] as $to) {
            expect(fn () => $states->move($id, $to, $this->system))->toThrow(OrderRefused::class);
        }

        expect(fn () => $states->move($id, OrderState::SentToShipstation, OrderActor::staff(superAdmin())))->toThrow(OrderRefused::class, 'Only the system')
            ->and(stateOf($id))->toBe('approved');
    });
});
