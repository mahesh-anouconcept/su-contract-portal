<?php

namespace App\Orders;

use App\Allowances\StaffActor;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\StaffContracts;
use App\ContractEngine\Guided\SetupChoices;
use App\ContractEngine\TimeWindows;
use App\Emails\EmailLink;
use App\Emails\OrderEmails;
use App\Enums\ApprovalMode;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Lunar\Models\OrderLine;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Notifications\ApprovalPassedToStaff;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/**
 * Approval routing and decisions (plan, "Approvals").
 *
 * - The mode comes from the order's own pinned contract version (OrderRules). `both` is two steps
 *   in sequence, client admin first, then Southern Uniforms. Step 2 starts only when step 1 is
 *   approved, so each step's window counts from its own start.
 * - The client step is for the contract's main admin, holding `orders.approve`, who can see the buyer (down, never
 *   sideways: ClientAccess::canSee), as the setting's label says ("the main admin approves").
 *   Nobody approves their own order, as buyer or wearer. If no such person exists (the main
 *   admin's own order, or nobody above the buyer) the client step goes to Southern Uniforms.
 * - The Southern Uniforms step needs the staff permission `Approve:Order`, re-read for the person
 *   signed in on the staff guard (no staff-access lock). When the "assigned contracts" scope for
 *   staff exists, it must be checked here too.
 * - Lock order: actor (and the buyer, for a client approver), the order row, then allowance
 *   accounts (rejection releases them).
 */
final class OrderApprovals
{
    public const APPROVE_PERMISSION = 'Approve:Order';

    public function __construct(
        private readonly ClientAccess $access,
        private readonly OrderStates $states,
        private readonly OrderExits $exits,
        private readonly OrderEmails $emails,
    ) {}

    /**
     * Starts approval for a locked order that is ready for it (after submit, or after payment):
     * the order becomes approved at once if no approval is needed, or waits with step 1 open.
     */
    public function start(OrderDetail $locked, OrderActor $actor, ?string $reason = null): void
    {
        $mode = $locked->approval_mode ?? throw new OrderRefused('This order has not been submitted.');

        if (! $this->needsApproval($mode, $locked)) {
            $this->states->apply($locked, OrderState::Approved, $actor, $reason ?? 'No approval needed');

            return;
        }

        $buyer = Membership::query()->findOrFail($locked->buyer_membership_id);
        $kind = match ($mode) {
            ApprovalMode::Su => OrderApproval::SU,
            ApprovalMode::OverAllocationOnly => OrderRules::overAllocationApprover($locked->version),
            ApprovalMode::ClientAdmin, ApprovalMode::Both => OrderApproval::CLIENT_ADMIN,
            ApprovalMode::None => throw new OrderRefused('This order needs no approval.'),
        };

        // The client step falls back to Southern Uniforms if nobody on the client's side may approve.
        if ($kind === OrderApproval::CLIENT_ADMIN && ! $this->hasClientApprover($buyer, $locked->wearer_membership_id)) {
            $kind = OrderApproval::SU;
        }

        $round = (int) OrderApproval::query()->where('order_id', $locked->order_id)->max('round') + 1;
        $this->openStep($locked, $round, 1, $kind);
        $this->states->apply($locked, OrderState::AwaitingApproval, $actor, $reason ?? 'Waiting for '.SetupChoices::approverIn($kind === OrderApproval::SU ? 'su' : 'client_admin'));
    }

    /**
     * Sends an approved order back for approval (task 16: an edit changed what must be approved).
     * Runs the routing again with a new round of steps.
     */
    public function restart(int $orderId, OrderActor $actor, string $reason): void
    {
        if ($actor->type !== OrderActor::SYSTEM) {
            throw new OrderRefused('Only the system restarts an approval.');
        }

        DB::transaction(function () use ($orderId, $actor, $reason): void {
            $locked = $this->states->lock($orderId);

            if ($locked->state !== OrderState::Approved) {
                throw new OrderRefused('Only an approved order can be sent back for approval.');
            }

            $mode = $locked->approval_mode ?? throw new OrderRefused('This order has not been submitted.');

            if (! $this->needsApproval($mode, $locked)) {
                return;
            }

            $this->start($locked, $actor, $reason);
        });
    }

    /** @param  Staff|Membership  $by  the signed-in person; re-read here */
    public function approve(int $orderId, Staff|Membership $by, ?string $note = null): void
    {
        $this->decide($orderId, $by, true, $note);
    }

    /** @param  Staff|Membership  $by  the signed-in person; re-read here */
    public function reject(int $orderId, Staff|Membership $by, string $reason): void
    {
        $this->decide($orderId, $by, false, $reason);
    }

    /** May this client person decide this buyer's client approval step? Only the main admin (the step is "the main admin approves"). No locks: for screens and routing. */
    public function mayApprove(Membership $approver, Membership $buyer, ?int $wearerId = null): bool
    {
        return $approver->is_main_admin && $this->holdsApprovalOver($approver, $buyer, $wearerId);
    }

    /**
     * Does this person hold "approve their team's orders" over this buyer (above the buyer, and not the buyer or wearer)? A manager who does may
     * read the order and its comments, but only the main admin decides the step (mayApprove).
     */
    public function holdsApprovalOver(Membership $approver, Membership $buyer, ?int $wearerId = null): bool
    {
        return $approver->isActive()
            && ! $approver->is($buyer)
            && $approver->getKey() !== $wearerId
            && $this->access->can($approver, ClientPermissions::APPROVE_ORDERS)
            && $this->access->canSee($approver, $buyer);
    }

    /**
     * The orders that have a client step open, in ascending order id. A caller that must re-route
     * them (a person left, or was deactivated) locks all of them in this order first, then calls
     * rerouteIfNoApprover() on each, so the lock order holds (Task 11C).
     *
     * @return list<int>
     */
    public function ordersWaitingOnClient(): array
    {
        return OrderApproval::query()->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING)
            ->distinct()->orderBy('order_id')->pluck('order_id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** Locks every order with a client step open, in ascending id, before any audited write. Inside a transaction. */
    public function lockOrdersWaitingOnClient(): void
    {
        foreach ($this->ordersWaitingOnClient() as $orderId) {
            $this->states->lock($orderId);
        }
    }

    /**
     * Sends a locked order's open client step to Southern Uniforms if nobody on the client's side
     * may decide it any more (the last approver left or was deactivated). The step's time starts
     * again, the change is audited with the step, and the staff who may approve are told. Returns
     * false, changing nothing, if the step is not open or an approver is still there. The caller
     * holds the order lock inside a transaction.
     */
    public function rerouteIfNoApprover(OrderDetail $locked): bool
    {
        if ($locked->state !== OrderState::AwaitingApproval) {
            return false;
        }

        $step = OrderApproval::query()->where('order_id', $locked->order_id)->where('kind', OrderApproval::CLIENT_ADMIN)
            ->where('decision', OrderApproval::PENDING)->orderBy('step')->lockForWrite()->first();

        if ($step === null) {
            return false;
        }

        $buyer = $locked->buyer_membership_id === null ? null : Membership::query()->find($locked->buyer_membership_id);

        if ($buyer !== null && $this->hasClientApprover($buyer, $locked->wearer_membership_id)) {
            return false;
        }

        $step->forceFill(['kind' => OrderApproval::SU, 'expires_at' => TimeWindows::of($locked->version)->approvalExpiresAt(now())])->save();
        $this->tellStaff($locked);

        return true;
    }

    /**
     * Re-routes every open client step in the contract that has no approver left. For a plain
     * deactivation; a person leaving locks the orders itself (Leavers). Runs inside a transaction.
     *
     * @return list<int> the orders re-routed
     */
    public function rerouteAllWithoutApprover(): array
    {
        $done = [];

        foreach ($this->ordersWaitingOnClient() as $orderId) {
            if ($this->rerouteIfNoApprover($this->states->lock($orderId))) {
                $done[] = $orderId;
            }
        }

        return $done;
    }

    private function tellStaff(OrderDetail $order): void
    {
        $staff = StaffContracts::recipientsFor($order->contract_id, self::APPROVE_PERMISSION);

        if ($staff->isEmpty()) {
            return;
        }

        Notification::send($staff, new ApprovalPassedToStaff(
            $order->contract_id,
            '#'.$order->order_id,
            $order->employer_total_cents + $order->card_total_cents,
            EmailLink::to('staff-approvals', 7),
        ));
    }

    private function decide(int $orderId, Staff|Membership $by, bool $approve, ?string $text): void
    {
        $text = $text === null ? null : trim($text);

        if (! $approve && ($text === null || mb_strlen($text) < 3)) {
            throw new OrderRefused('Say why the order is rejected.');
        }

        if ($text !== null && mb_strlen($text) > 500) {
            throw new OrderRefused('Keep the note to 500 characters.');
        }

        DB::transaction(function () use ($orderId, $by, $approve, $text): void {
            // The contract row comes first, as in checkout and as People changes take it: lock order is contract, then people (G2).
            // Only an approval needs it: a rejection must still work after the contract ended.
            $contract = $approve && app(ContractContext::class)->has()
                ? Contract::query()->whereKey(app(ContractContext::class)->id())->sharedLock()->firstOrFail()
                : null;

            if ($by instanceof Staff) {
                $staff = StaffActor::assert($by, self::APPROVE_PERMISSION);
                $member = null;
                $actor = OrderActor::staff($staff);
            } else {
                $member = $this->lockClientApprover($orderId, $by);
                $staff = null;
                $actor = OrderActor::client($member);
            }

            $locked = $this->states->lock($orderId);

            if ($locked->state !== OrderState::AwaitingApproval) {
                throw new OrderRefused('This order isn’t waiting for approval.');
            }

            // An order that waited through the end or a pause is not approved: the same window checkout uses, on the locked row (G2).
            if ($approve) {
                $contract ??= throw new \LogicException('Approving needs the contract locked before the order: set the contract context first.');
                $closed = app(OrderingWindow::class)->reasonFor($contract);

                if ($closed !== null || ! in_array($contract->status, [ContractStatus::Live, ContractStatus::Ending], true)) {
                    throw new OrderRefused('This contract isn’t taking orders, so this order can’t be approved.'.($closed === null ? '' : ' '.$closed));
                }
            }

            $step = $this->currentStep($locked) ?? throw new OrderRefused('This order has no open approval step.');
            $kind = $staff === null ? OrderApproval::CLIENT_ADMIN : OrderApproval::SU;

            if ($step->kind !== $kind) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }

            if ($step->expires_at->lte(now())) {
                throw new OrderRefused('The time to approve this order has run out.');
            }

            $step->forceFill([
                'decision' => $approve ? OrderApproval::APPROVED : OrderApproval::REJECTED,
                'decided_by_membership_id' => $member?->getKey(),
                'decided_by_staff_id' => $staff?->getKey(),
                'decided_at' => now(),
                'reason' => $text === '' ? null : $text,
            ])->save();

            if (! $approve) {
                $this->exits->leave($locked, OrderState::Rejected, $actor, $text);
                $this->emails->approvalResult($locked, false);

                return;
            }

            if ($step->step === 1 && $step->kind === OrderApproval::CLIENT_ADMIN && $locked->approval_mode === ApprovalMode::Both) {
                $this->openStep($locked, $step->round, 2, OrderApproval::SU);

                return;
            }

            // The approver said yes to the whole order, including what went past the limit: that part is recorded as approved.
            $overLimit = OrderLine::query()->where('order_id', $locked->order_id)->where('over_limit', true)->whereNull('over_limit_approved_at')->orderBy('id')->get();

            foreach ($overLimit as $line) {
                $line->forceFill(['over_limit_approved_at' => now()])->save();
            }

            $this->states->apply($locked, OrderState::Approved, $actor, $text ?? ($overLimit->isEmpty() ? null : 'Approved, including what went over the limit'));
            // Only the final decision: a first step of two sends nothing to the buyer.
            $this->emails->approvalResult($locked, true);
        });
    }

    /**
     * Locks the signed-in client approver and the buyer (ascending id), after checking the order
     * is not their own. The order row is locked after this, in decide().
     */
    private function lockClientApprover(int $orderId, Membership $by): Membership
    {
        $detail = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
        $buyer = $detail->buyer_membership_id === null ? null : Membership::query()->find($detail->buyer_membership_id);

        if ($buyer === null) {
            throw new OrderRefused('This order has no buyer to approve for.');
        }

        if ($by->getKey() === $buyer->getKey() || $by->getKey() === $detail->wearer_membership_id) {
            throw new OrderRefused('Nobody approves their own order.');
        }

        [$approver] = $this->access->lockActorAndTarget($by, $buyer, ClientPermissions::APPROVE_ORDERS);

        // "The main admin approves": a manager with the permission who is not the main admin can't decide the client step.
        if (! $approver->is_main_admin) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $approver;
    }

    private function currentStep(OrderDetail $locked): ?OrderApproval
    {
        $round = (int) OrderApproval::query()->where('order_id', $locked->order_id)->max('round');

        return OrderApproval::query()->where('order_id', $locked->order_id)->where('round', $round)
            ->where('decision', OrderApproval::PENDING)->orderBy('step')->lockForWrite()->first();
    }

    private function openStep(OrderDetail $locked, int $round, int $step, string $kind): void
    {
        $approval = new OrderApproval;
        $approval->forceFill([
            'order_id' => $locked->order_id,
            'round' => $round,
            'step' => $step,
            'kind' => $kind,
            'decision' => OrderApproval::PENDING,
            'expires_at' => TimeWindows::of($locked->version)->approvalExpiresAt(now()),
        ])->save();

        // Only a client-admin step is emailed. A Southern Uniforms step has its own inbox and sends nothing.
        if ($kind === OrderApproval::CLIENT_ADMIN) {
            $buyer = Membership::query()->findOrFail($locked->buyer_membership_id);
            $this->emails->approvalRequest($locked, $this->clientApprovers($buyer, $locked->wearer_membership_id));
        }
    }

    /** A line with every unit cancelled no longer counts as past the allowance. */
    private function needsApproval(ApprovalMode $mode, OrderDetail $order): bool
    {
        return match ($mode) {
            ApprovalMode::None => false,
            ApprovalMode::OverAllocationOnly => OrderRules::pastAllowance($order->version, OrderLine::query()->where('order_id', $order->order_id)->where('line_type', 'product')->whereColumn('cancelled', '<', 'quantity')->pluck('allowance_group_id')),
            default => true,
        };
    }

    private function hasClientApprover(Membership $buyer, ?int $wearerId): bool
    {
        return $this->clientApprovers($buyer, $wearerId)->isNotEmpty();
    }

    /**
     * The active people who may decide the client step: the contract's main admin (not the buyer or wearer), activated, with sign-in
     * set up. An invited person who has not activated yet is not one of them, so gets no email.
     *
     * @return Collection<int, Membership>
     */
    private function clientApprovers(Membership $buyer, ?int $wearerId): Collection
    {
        return Membership::query()->with(['role', 'user'])->whereNull('deactivated_at')->where('is_recipient', false)
            ->where('is_main_admin', true)
            ->orderBy('id')->get()
            ->filter(fn (Membership $candidate): bool => $candidate->user?->getAttribute('activated_at') !== null
                && filled($candidate->user->getAppAuthenticationSecret())
                && $this->mayApprove($candidate, $buyer, $wearerId))
            ->values();
    }
}
