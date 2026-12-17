<?php

use App\Enums\OrderState;
use App\Enums\Payer;
use App\Exceptions\ContractMismatch;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Models\RefundRequest;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use App\Orders\OrderStates;
use App\Orders\OrderSubmission;
use App\Orders\PlacedLine;
use App\Orders\RefundRequests;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSessions;

/*
 * Two clients: a person or staff member working inside contract A can't read, change or attach
 * to anything of contract B, by id, through any service, or by a crafted write.
 */

beforeEach(function () {
    FakeSessions::use();
    // Contract B: a paid order waiting for approval, with a refund and a decision on record.
    $this->b = orderWorld(approvals: ['mode' => 'su'], legacy: true);
    $this->orderB = submitOrder($this->b['eastUser'], $this->b['eastUser'], [
        plannedLine($this->b['product'], 2, group: $this->b['tops']->id),
        plannedLine($this->b['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($this->orderB);
    $this->draftB = placeOrder($this->b['eastUser'], $this->b['eastUser'], [plannedLine($this->b['product'], 1, group: $this->b['tops']->id)]);
    // Contract A.
    $this->a = orderWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    $this->orderA = submitOrder($this->a['eastUser'], $this->a['eastUser'], [plannedLine($this->a['product'], 1, group: $this->a['tops']->id)]);
    $this->lineB = DB::table('lunar_order_lines')->where('order_id', $this->orderB)->where('payer', 'employee')->value('id');
});

it('shows contract A only its own orders, approvals and logs', function () {
    expect(OrderDetail::query()->pluck('order_id')->all())->toBe([$this->orderA])
        ->and(OrderApproval::query()->pluck('order_id')->unique()->all())->toBe([$this->orderA])
        ->and(OrderStateChange::query()->pluck('order_id')->unique()->all())->toBe([$this->orderA])
        ->and(RefundRequest::query()->count())->toBe(0)
        ->and(OrderDetail::query()->where('order_id', $this->orderB)->exists())->toBeFalse();
});

it('refuses every action on contract B’s order by id, whoever asks, and changes nothing', function () {
    $staff = signedIn(staffWith(['Approve:Order', 'Cancel:Order']));
    actAs($this->a['owner']);
    $before = orderData();
    $b = $this->orderB;
    $actions = [
        'lock' => fn () => app(OrderStates::class)->lock($b),
        'approve as staff' => fn () => app(OrderApprovals::class)->approve($b, $staff),
        'reject as staff' => fn () => app(OrderApprovals::class)->reject($b, $staff, 'Not yours'),
        'approve as the main admin' => fn () => app(OrderApprovals::class)->approve($b, $this->a['owner']),
        'cancel as staff' => fn () => app(OrderExits::class)->cancel($b, $staff, 'Not yours'),
        'cancel as a client' => fn () => app(OrderExits::class)->cancel($b, $this->a['owner'], 'Not yours'),
        'expire payment' => fn () => app(OrderExits::class)->expirePayment($b),
        'expire approval' => fn () => app(OrderExits::class)->expireApproval($b),
        'payment received' => fn () => app(OrderPayments::class)->received($b),
        'shipping move' => fn () => app(OrderStates::class)->move($b, OrderState::SentToShipstation, OrderActor::system('x')),
        'submit' => fn () => app(OrderSubmission::class)->submit($this->draftB, $this->a['eastUser']),
    ];

    foreach ($actions as $name => $action) {
        expect($action)->toThrow(ModelNotFoundException::class, '', "{$name} must not find another contract's order");
    }

    expect(orderData())->toBe($before);
});

it('refuses a refund against contract B’s order or line', function () {
    $foreign = new PlacedLine($this->lineB, $this->a['eastUser']->id, $this->a['product'], 'Polo', 1, 0, Payer::Employee, null, 1100, 1100, 100);

    expect(fn () => DB::transaction(fn () => app(RefundRequests::class)->request(app(OrderStates::class)->lock($this->orderB), $foreign, 'x', 100)))
        ->toThrow(ModelNotFoundException::class);
});

describe('creating and attaching across contracts', function () {
    it('refuses a buyer, wearer or wearer’s order line from another contract', function () {
        actAs($this->a['eastAdmin']);
        $draft = placeOrder($this->a['eastAdmin'], $this->a['eastAdmin'], [plannedLine($this->a['product'], 1, group: $this->a['tops']->id)]);

        // The other contract's person isn't visible at all, so they can't be the wearer.
        expect(fn () => app(OrderSubmission::class)->submit($draft, $this->b['eastUser']))->toThrow(AuthorizationException::class);

        // And the database refuses a crafted write that points at them.
        $detail = orderOf($draft)->id;
        expect(dbRefuses(fn () => DB::table('order_details')->where('id', $detail)->update(['buyer_membership_id' => $this->b['eastUser']->id])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('order_details')->where('id', $detail)->update(['wearer_membership_id' => $this->b['eastUser']->id])))->toBeTrue();
    });

    it('refuses approval, refund and log rows that point at another contract’s order or person', function () {
        $contract = $this->a['contract']->id;
        $now = ['created_at' => now(), 'updated_at' => now()];
        $step = ['contract_id' => $contract, 'order_id' => $this->orderB, 'round' => 1, 'step' => 1, 'kind' => 'su', 'expires_at' => now()->addDay(), ...$now];

        expect(dbRefuses(fn () => DB::table('order_approvals')->insert($step)))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('refund_requests')->insert(['contract_id' => $contract, 'order_id' => $this->orderB, 'order_line_id' => 1, 'cause' => 'x', 'amount_cents' => 1, ...$now])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('order_state_changes')->insert(['contract_id' => $contract, 'order_id' => $this->orderB, 'from_state' => 'draft', 'to_state' => 'approved', 'actor_type' => 'system', 'actor_label' => 'x', 'created_at' => now()])))->toBeTrue();

        $own = OrderApproval::query()->where('order_id', $this->orderA)->sole();
        expect(dbRefuses(fn () => DB::table('order_approvals')->where('id', $own->id)->update([
            'decision' => 'approved', 'decided_at' => now(), 'decided_by_membership_id' => $this->b['owner']->id,
        ])))->toBeTrue();
    });

    it('refuses to create a record in another contract through the models', function () {
        foreach ([new OrderApproval, new RefundRequest, new OrderStateChange] as $record) {
            $record->forceFill(['contract_id' => $this->b['contract']->id, 'order_id' => $this->orderB]);

            expect(fn () => $record->save())->toThrow(ContractMismatch::class);
        }

        expect(app(ContractContext::class)->id())->toBe($this->a['contract']->id);
    });

    it('refuses a client approver from another contract on this contract’s order', function () {
        actAs($this->b['owner']);

        // Signed in as a person of contract B, but working in contract A.
        expect(fn () => app(OrderApprovals::class)->approve($this->orderA, $this->b['owner']))->toThrow(AuthorizationException::class)
            ->and(stateOf($this->orderA))->toBe('awaiting_approval');
    });
});
