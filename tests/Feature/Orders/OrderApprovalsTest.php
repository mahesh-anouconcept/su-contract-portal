<?php

use App\Allowances\Allowances;
use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderStateChange;
use App\Models\RefundRequest;
use App\Orders\OrderApprovals;
use App\Orders\OrderPayments;
use App\Orders\OrderRefused;
use App\Orders\OrderRules;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * Approval routing, in every mode, and who may decide: see down, never sideways, never your own
 * order, and the right kind of person for each step.
 */

/** Submits an order of $quantity funded tops (employer pays) for the east user. */
function eastOrder(int $quantity = 1): int
{
    $t = test();

    return submitOrder($t->w['eastUser'], $t->w['eastUser'], [plannedLine($t->w['product'], $quantity, group: $t->w['tops']->id)]);
}

function approvalSteps(int $orderId): array
{
    return OrderApproval::query()->where('order_id', $orderId)->orderBy('round')->orderBy('step')->get()
        ->map(fn (OrderApproval $a): string => "{$a->step}:{$a->kind}:{$a->decision}")->all();
}

/** The approval service as a signed-in staff member holding Approve:Order. */
function approveAsStaff(int $orderId, ?string $note = null): void
{
    $staff = signedIn(staffWith(['Approve:Order']));
    app(OrderApprovals::class)->approve($orderId, $staff, $note);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Australia/Sydney'));
});

describe('each approval mode', function () {
    it('su: Southern Uniforms staff approve, and the step expires after the contract’s window', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $id = eastOrder();

        expect(stateOf($id))->toBe('awaiting_approval')
            ->and(approvalSteps($id))->toBe(['1:su:pending'])
            ->and(OrderApproval::query()->sole()->expires_at->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-24 10:00', 'Australia/Sydney')->utc()->toIso8601String());

        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->approve($id, $staff, 'Looks right');

        expect(stateOf($id))->toBe('approved')
            ->and(approvalSteps($id))->toBe(['1:su:approved'])
            ->and(OrderApproval::query()->sole()->only(['decided_by_staff_id', 'decided_by_membership_id', 'reason']))->toBe(['decided_by_staff_id' => $staff->id, 'decided_by_membership_id' => null, 'reason' => 'Looks right'])
            ->and(OrderStateChange::query()->where('to_state', 'approved')->sole()->actor_id)->toBe($staff->id);
    });

    it('client_admin: the branch admin approves, and the main admin may too', function () {
        $this->w = orderWorld(approvals: ['mode' => 'client_admin']);
        $id = eastOrder();
        expect(approvalSteps($id))->toBe(['1:client_admin:pending']);

        actAs($this->w['eastAdmin']);
        app(OrderApprovals::class)->approve($id, $this->w['eastAdmin']);
        expect(stateOf($id))->toBe('approved')
            ->and(OrderApproval::query()->sole()->decided_by_membership_id)->toBe($this->w['eastAdmin']->id);

        $second = eastOrder();
        actAs($this->w['owner']);
        app(OrderApprovals::class)->approve($second, $this->w['owner']);
        expect(stateOf($second))->toBe('approved');
    });

    it('both: client admin first, then Southern Uniforms, each step’s window counting from its own start', function () {
        $this->w = orderWorld(approvals: ['mode' => 'both']);
        $id = eastOrder();
        expect(approvalSteps($id))->toBe(['1:client_admin:pending']);

        // Southern Uniforms can't jump the queue.
        $staff = signedIn(staffWith(['Approve:Order']));
        expect(fn () => app(OrderApprovals::class)->approve($id, $staff))->toThrow(AuthorizationException::class);

        $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00', 'Australia/Sydney'));
        actAs($this->w['eastAdmin']);
        app(OrderApprovals::class)->approve($id, $this->w['eastAdmin']);

        expect(stateOf($id))->toBe('awaiting_approval')
            ->and(approvalSteps($id))->toBe(['1:client_admin:approved', '2:su:pending'])
            ->and(OrderApproval::query()->where('step', 2)->sole()->expires_at->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-26 09:00', 'Australia/Sydney')->utc()->toIso8601String());

        // The client admin can't decide the Southern Uniforms step.
        expect(fn () => app(OrderApprovals::class)->approve($id, $this->w['eastAdmin']))->toThrow(AuthorizationException::class);

        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->approve($id, $staff);
        expect(stateOf($id))->toBe('approved')->and(approvalSteps($id))->toBe(['1:client_admin:approved', '2:su:approved']);
    });

    it('over_allocation_only: an order inside the allowance needs no approval; one with a card line goes to Southern Uniforms by default', function () {
        $this->w = orderWorld(approvals: ['mode' => 'over_allocation_only']);
        $inside = eastOrder(2);
        expect(stateOf($inside))->toBe('approved')->and(approvalSteps($inside))->toBe([]);

        $over = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        expect(stateOf($over))->toBe('awaiting_payment');
        app(OrderPayments::class)->received($over);

        expect(stateOf($over))->toBe('awaiting_approval')->and(approvalSteps($over))->toBe(['1:su:pending']);
    });

    it('over_allocation_only: the contract can name the client admin as the approver', function () {
        $this->w = orderWorld(approvals: ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin']);
        $over = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        app(OrderPayments::class)->received($over);

        expect(approvalSteps($over))->toBe(['1:client_admin:pending']);
    });

    it('starts the approval window when payment arrives, not when the order is placed', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        expect(approvalSteps($id))->toBe([]);

        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Australia/Sydney'));
        app(OrderPayments::class)->received($id);

        expect(OrderApproval::query()->sole()->expires_at->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-24 10:30', 'Australia/Sydney')->utc()->toIso8601String());
    });
});

describe('which mode applies', function () {
    it('takes a setting for the person first, then the most specific rule, then the contract default', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $user = $this->w['eastUser'];
        $user->forceFill(['department' => 'Nursing', 'job_role' => 'Nurse'])->save();
        $mode = fn (array $approvals): string => app()->make(OrderRules::class)::approvalMode(publishVersion(orderParts(approvals: $approvals)), $user->fresh())->value;

        expect($mode(['mode' => 'su']))->toBe('su')
            ->and($mode(['mode' => 'su', 'rules' => [['mode' => 'none', 'department' => 'Nursing']]]))->toBe('none')
            ->and($mode(['mode' => 'su', 'rules' => [['mode' => 'none', 'department' => 'Nursing'], ['mode' => 'both', 'department' => 'Nursing', 'job_role' => 'Nurse']]]))->toBe('both')
            ->and($mode(['mode' => 'su', 'rules' => [['mode' => 'none', 'department' => 'Nursing'], ['mode' => 'client_admin', 'job_role' => 'Nurse']]]))->toBe('client_admin')
            ->and($mode(['mode' => 'su', 'rules' => [['mode' => 'none', 'department' => 'Kitchen']]]))->toBe('su')
            ->and($mode(['mode' => 'su', 'rules' => [['mode' => 'both', 'department' => 'Nursing']], 'people' => [['membership_id' => $user->id, 'mode' => 'none']]]))->toBe('none')
            ->and($mode(['mode' => 'none', 'rules' => [['mode' => 'client_admin', 'account_id' => $user->account_id]]]))->toBe('client_admin');
    });

    it('breaks a tie between equally specific rules with the stricter mode', function () {
        $this->w = orderWorld();
        $user = $this->w['eastUser'];
        $user->forceFill(['department' => 'Nursing', 'job_role' => 'Nurse'])->save();
        $version = publishVersion(orderParts(approvals: ['mode' => 'none', 'rules' => [['mode' => 'client_admin', 'department' => 'Nursing'], ['mode' => 'su', 'job_role' => 'Nurse']]]));

        expect(OrderRules::approvalMode($version, $user->fresh())->value)->toBe('su');
    });

    it('requires Southern Uniforms approval when the contract has no approval settings, and refuses a mode it doesn’t know', function () {
        $this->w = orderWorld();
        $user = $this->w['eastUser'];

        expect(OrderRules::approvalMode(publishVersion(contractParts()), $user)->value)->toBe('su')
            ->and(fn () => OrderRules::approvalMode(publishVersion(orderParts(approvals: ['mode' => 'whenever'])), $user))
            ->toThrow(ContractRulesRefused::class);
    });

    it('uses the version the order was placed under, not a newer one', function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $id = eastOrder();
        publishVersion(orderParts(approvals: ['mode' => 'none']));

        $second = eastOrder();
        expect(stateOf($id))->toBe('awaiting_approval')->and(stateOf($second))->toBe('approved')
            ->and(orderOf($id)->approval_mode->value)->toBe('su');
    });
});

describe('when no client approver is eligible', function () {
    it('sends the main admin’s own order to Southern Uniforms under client_admin and both', function () {
        foreach (['client_admin', 'both'] as $mode) {
            $this->w = orderWorld(approvals: ['mode' => $mode]);
            $id = submitOrder($this->w['owner'], $this->w['owner'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);

            expect(approvalSteps($id))->toBe(['1:su:pending']);
            approveAsStaff($id);
            expect(stateOf($id))->toBe('approved')->and(approvalSteps($id))->toBe(['1:su:approved']);
        }
    });

    it('sends the order to Southern Uniforms when nobody above the buyer may approve', function () {
        $this->w = clientWorld(ceiling: array_values(array_diff(P::all(), [P::APPROVE_ORDERS])));
        useStubOrders();
        $parts = orderParts(approvals: ['mode' => 'client_admin']);
        $parts['client_access'] = [['type' => 'access_ceiling', 'data' => ['permissions' => array_values(array_diff(P::all(), [P::APPROVE_ORDERS]))]]];
        publishVersion($parts);
        $this->w['product'] = contractProduct();
        $this->w['tops'] = allowanceGroup('Tops', [$this->w['product']]);
        app(Allowances::class)->start($this->w['eastUser']);
        $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);

        expect(approvalSteps($id))->toBe(['1:su:pending']);
    });

    it('doesn’t count the buyer’s own wearer, a peer or someone below as an approver', function () {
        $this->w = orderWorld(approvals: ['mode' => 'client_admin']);
        // The east admin orders; the only people able to approve are above them: the main admin.
        $id = submitOrder($this->w['eastAdmin'], $this->w['eastAdmin'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        expect(approvalSteps($id))->toBe(['1:client_admin:pending']);

        $peer = $this->w['westAdmin'];
        actAs($peer);
        expect(fn () => app(OrderApprovals::class)->approve($id, $peer))->toThrow(AuthorizationException::class);
        actAs($this->w['owner']);
        app(OrderApprovals::class)->approve($id, $this->w['owner']);
        expect(stateOf($id))->toBe('approved');
    });
});

describe('who may decide a client step', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'client_admin']);
        $this->id = eastOrder();
        $this->try = function (Membership $by, bool $approve = true) {
            actAs($by);

            return $approve ? app(OrderApprovals::class)->approve($this->id, $by) : app(OrderApprovals::class)->reject($this->id, $by, 'Not needed');
        };
    });

    it('refuses everyone who isn’t above the buyer in the buyer’s own part of the organisation, and changes nothing', function () {
        $sameLevel = approverIn($this->w['east'], 10);
        $sameLevel->role->forceFill(['permissions' => [P::APPROVE_ORDERS]])->save();
        $noPermission = clientMember($this->w['main'], ClientRole::factory()->create(['name' => 'Manager', 'level' => 60, 'permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]]));
        $otherBranch = $this->w['westAdmin'];
        $below = approverIn($this->w['east'], 5);
        $lowerChild = approverIn(Account::factory()->create(['name' => 'East kiosk', 'parent_id' => $this->w['east']->id]), 70);
        $before = orderData();

        // The kiosk admin has a higher level but sits in a branch under East, not above the buyer.
        foreach ([$sameLevel, $noPermission, $otherBranch, $below, $lowerChild] as $who) {
            expect(fn () => ($this->try)($who))->toThrow(AuthorizationException::class)
                ->and(fn () => ($this->try)($who, false))->toThrow(AuthorizationException::class);
        }

        expect(orderData())->toBe($before)->and(stateOf($this->id))->toBe('awaiting_approval');
    });

    it('refuses a deactivated approver and someone who isn’t the signed-in person', function () {
        $admin = $this->w['eastAdmin'];
        $admin->forceFill(['deactivated_at' => now()])->save();
        expect(fn () => ($this->try)($admin))->toThrow(AuthorizationException::class);

        $admin->forceFill(['deactivated_at' => null])->save();
        actAs($this->w['westUser']);
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $admin))->toThrow(AuthorizationException::class);
        auth('web')->logout();
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $admin))->toThrow(AuthorizationException::class)
            ->and(stateOf($this->id))->toBe('awaiting_approval');
    });

    it('refuses an approver whose permission or ceiling was lowered, straight away', function () {
        setCeiling($this->w['contract'], array_values(array_diff(P::all(), [P::APPROVE_ORDERS])));

        expect(fn () => ($this->try)($this->w['eastAdmin']))->toThrow(AuthorizationException::class);
    });

    it('never lets anyone approve their own order, as buyer or as wearer', function () {
        $admin = $this->w['eastAdmin'];
        $own = submitOrder($admin, $admin, [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        actAs($admin);
        expect(fn () => app(OrderApprovals::class)->approve($own, $admin))->toThrow(OrderRefused::class, 'own order');

        // The admin buys for the east user, who is also an approver in a role of their own: still not theirs to approve.
        $admin->role->forceFill(['permissions' => [...$admin->role->permissions, P::ORDER_FOR_OTHERS]])->save();
        $this->w['eastUser']->role->forceFill(['permissions' => [P::ORDER_OWN, P::APPROVE_ORDERS]])->save();
        $forUser = submitOrder($admin, $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        actAs($this->w['eastUser']);
        expect(fn () => app(OrderApprovals::class)->approve($forUser, $this->w['eastUser']))->toThrow(OrderRefused::class, 'own order');
    });

    it('refuses a Southern Uniforms staff member on a client step, even a super admin', function () {
        $staff = signedIn(superAdmin());

        expect(fn () => app(OrderApprovals::class)->approve($this->id, $staff))->toThrow(AuthorizationException::class);
    });
});

describe('who may decide a Southern Uniforms step', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $this->id = eastOrder();
    });

    it('needs the Approve:Order permission, on the staff guard, for an active person', function () {
        $without = signedIn(staffWith(['Update:Contract']));
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $without))->toThrow(AuthorizationException::class);

        $deactivated = staffWith(['Approve:Order']);
        signedIn($deactivated);
        $deactivated->forceFill(['deactivated_at' => now()])->save();
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $deactivated))->toThrow(AuthorizationException::class);

        $holder = staffWith(['Approve:Order']);
        $other = signedIn(staffWith(['Approve:Order']));
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $holder))->toThrow(AuthorizationException::class)
            ->and($other)->not->toBeNull();

        // A client person can't decide it either, whatever their role.
        actAs($this->w['owner']);
        expect(fn () => app(OrderApprovals::class)->approve($this->id, $this->w['owner']))->toThrow(AuthorizationException::class)
            ->and(stateOf($this->id))->toBe('awaiting_approval');
    });
});

describe('deciding twice, and out of order', function () {
    beforeEach(function () {
        $this->w = orderWorld(approvals: ['mode' => 'su']);
        $this->id = eastOrder();
    });

    it('approves once: a second approval, or a rejection after approval, is refused', function () {
        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->approve($this->id, $staff);
        $before = orderData();

        expect(fn () => app(OrderApprovals::class)->approve($this->id, $staff))->toThrow(OrderRefused::class, 'isn’t waiting for approval')
            ->and(fn () => app(OrderApprovals::class)->reject($this->id, $staff, 'Too late'))->toThrow(OrderRefused::class)
            ->and(orderData())->toBe($before);
    });

    it('can’t approve an order after it was rejected', function () {
        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->reject($this->id, $staff, 'Wrong size');

        expect(stateOf($this->id))->toBe('rejected')
            ->and(fn () => app(OrderApprovals::class)->approve($this->id, $staff))->toThrow(OrderRefused::class)
            ->and(stateOf($this->id))->toBe('rejected');
    });

    it('needs a reason to reject, and keeps notes short', function () {
        $staff = signedIn(staffWith(['Approve:Order']));
        $before = orderData();

        expect(fn () => app(OrderApprovals::class)->reject($this->id, $staff, ' '))->toThrow(OrderRefused::class, 'Say why')
            ->and(fn () => app(OrderApprovals::class)->approve($this->id, $staff, str_repeat('x', 501)))->toThrow(OrderRefused::class)
            ->and(orderData())->toBe($before);
    });

    it('refuses to approve once the step’s time has run out', function () {
        $this->travelTo(now()->addDays(15));
        $staff = signedIn(staffWith(['Approve:Order']));

        expect(fn () => app(OrderApprovals::class)->approve($this->id, $staff))->toThrow(OrderRefused::class, 'run out')
            ->and(stateOf($this->id))->toBe('awaiting_approval');
    });

    it('can’t approve an order that isn’t waiting (a draft, or one waiting for payment)', function () {
        $draft = placeOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'])]);
        $paying = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        $staff = signedIn(staffWith(['Approve:Order']));

        expect(fn () => app(OrderApprovals::class)->approve($draft, $staff))->toThrow(OrderRefused::class)
            ->and(fn () => app(OrderApprovals::class)->approve($paying, $staff))->toThrow(OrderRefused::class);
    });
});

it('writes an audit for every approval step and decision', function () {
    $this->w = orderWorld(approvals: ['mode' => 'both']);
    $id = eastOrder();
    actAs($this->w['eastAdmin']);
    app(OrderApprovals::class)->approve($id, $this->w['eastAdmin']);

    $type = (new OrderApproval)->getMorphClass();
    $step1 = OrderApproval::query()->where('step', 1)->sole();
    $events = Audit::query()->where('auditable_type', $type)->orderBy('id')->pluck('event')->all();

    expect($events)->toBe(['created', 'updated', 'created'])
        ->and(Audit::query()->where('auditable_type', $type)->where('auditable_id', $step1->id)->where('event', 'updated')->sole()->new_values['decision'])->toBe('approved');
});

it('refuses, in the database, a step decided by the wrong kind of person', function () {
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    $id = eastOrder();
    $step = OrderApproval::query()->where('order_id', $id)->sole();
    $staff = superAdmin();

    $decide = fn (array $values) => dbRefuses(fn () => DB::table('order_approvals')->where('id', $step->id)->update(['decided_at' => now(), ...$values]));

    expect($decide(['decision' => 'approved', 'decided_by_membership_id' => $this->w['eastAdmin']->id]))->toBeTrue()
        ->and($decide(['decision' => 'rejected', 'decided_by_staff_id' => $staff->id, 'reason' => null]))->toBeTrue()
        ->and($decide(['decision' => 'approved', 'decided_by_staff_id' => $staff->id, 'decided_by_membership_id' => $this->w['eastAdmin']->id]))->toBeTrue()
        ->and($decide(['decision' => 'approved', 'decided_by_staff_id' => $staff->id]))->toBeFalse();
});

it('rejects an order paid by card: releases the allowance and requests a full refund', function () {
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [
        plannedLine($this->w['product'], 2, group: $this->w['tops']->id),
        plannedLine($this->w['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($id);
    expect(figures($this->w['eastUser'], $this->w['tops']))->toBe([0, 2, 0]);

    $staff = signedIn(staffWith(['Approve:Order']));
    app(OrderApprovals::class)->reject($id, $staff, 'Not authorised');

    expect(stateOf($id))->toBe('rejected')
        ->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([2, 0, 0])
        ->and(RefundRequest::query()->get()->map->only(['cause', 'amount_cents', 'status'])->all())->toBe([['cause' => 'exit:rejected', 'amount_cents' => 1100, 'status' => RefundStatus::Pending]])
        ->and(OrderApproval::query()->where('order_id', $id)->sole()->decision)->toBe('rejected');
});
