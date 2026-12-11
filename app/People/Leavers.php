<?php

namespace App\People;

use App\Allowances\Allowances;
use App\Allowances\Periods;
use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\MainAdminAlert;
use App\Enums\OrderState;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\PersonAddress;
use App\Models\User;
use App\Models\UserInvitation;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderStates;
use App\Orders\OrderSummary;
use App\Orders\PlacedLines;
use App\Support\ContractContext;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * "Mark as leaver" and "Undo leaving" (Task 11C). One transaction, one lock order:
 *
 *   1. the actor and the person (ClientAccess::lockActorAndTarget; for staff, the staff re-read, then the person),
 *      then the person's user row (before any audited write: the same order as removeNow and the purge),
 *   2. the person's open allowance requests,
 *   3. every order that matters, in ascending order id: the leaver's own open orders as wearer, and
 *      every order with a client approval step open (those may lose their last approver),
 *   4. every allowance account those orders reserved against, once, in ascending id. The first audited
 *      write (the person's own change) comes just before it, as in every order action: it takes the
 *      audit chain's head row first, and then accounts.
 *
 * Money moves only through OrderExits::leave (state, refund requests) and Allowances::release,
 * which OrderExits calls. This class computes no amount. The accounts are locked here, up front,
 * so OrderExits' own lock of them per order never takes a new lock and two orders can't deadlock.
 *
 * The row stays, so orders, the ledger and reports keep their history. The allowance is not
 * touched: ordering already refuses a deactivated wearer, so the balance stays frozen, and the next
 * reset expires it.
 */
final class Leavers
{
    /** Staff: mark a person as a leaver, and undo it. */
    public const PERMISSION = 'Leave:Membership';

    /** Orders that end through OrderExits when the wearer leaves. */
    private const CANCELLED_STATES = [OrderState::AwaitingPayment, OrderState::AwaitingApproval, OrderState::Approved];

    /** Orders the warehouse already has: staff decide, nothing is changed here. */
    private const WAREHOUSE_STATES = [OrderState::SentToShipstation, OrderState::PartiallyShipped];

    public function __construct(
        private readonly ClientAccess $access,
        private readonly ContractContext $context,
        private readonly OrderStates $states,
        private readonly OrderExits $exits,
        private readonly OrderApprovals $approvals,
        private readonly Allowances $allowances,
        private readonly PlacedLines $lines,
    ) {}

    /**
     * What marking this person would do to their orders, for the confirm step. No locks, no writes.
     *
     * @return array{cancel: list<array{order_id: int, state: string, employer_cents: int, card_cents: int}>, warehouse: list<int>}
     */
    public function preview(Membership $target): array
    {
        $orders = OrderDetail::query()->where('wearer_membership_id', $target->getKey())
            ->whereIn('state', array_map(fn (OrderState $state): string => $state->value, [...self::CANCELLED_STATES, ...self::WAREHOUSE_STATES]))
            ->orderBy('order_id')->get();

        return [
            'cancel' => $orders->filter(fn (OrderDetail $order): bool => in_array($order->state, self::CANCELLED_STATES, true))
                ->map(fn (OrderDetail $order): array => [
                    'order_id' => $order->order_id,
                    'state' => $order->state->label(),
                    'employer_cents' => $order->employer_total_cents,
                    'card_cents' => $order->card_total_cents,
                ])->values()->all(),
            'warehouse' => $orders->filter(fn (OrderDetail $order): bool => in_array($order->state, self::WAREHOUSE_STATES, true))
                ->pluck('order_id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
        ];
    }

    /** The plain-language list for the confirm step: what leaving does, with the orders and their amounts. */
    public function summary(Membership $target): string
    {
        $plan = $this->preview($target);
        $text = 'They are signed out at once and can’t sign in again. Their saved delivery addresses are removed, and their open allowance requests are declined. Their orders and history stay.';

        if ($plan['cancel'] !== []) {
            $text .= ' These open orders for them are cancelled, their allowance is given back and card payments are refunded: '.collect($plan['cancel'])
                ->map(fn (array $order): string => "order #{$order['order_id']} ({$order['state']}, employer {$this->dollars($order['employer_cents'])}, card {$this->dollars($order['card_cents'])})")->implode('; ').'.';
        }

        if ($plan['warehouse'] !== []) {
            $text .= ' Orders already with the warehouse are left for Southern Uniforms to decide: '.collect($plan['warehouse'])->map(fn (int $id): string => "#{$id}")->implode(', ').'.';
        }

        return $text;
    }

    /**
     * A client admin marks a person below them as a leaver (`people.deactivate`). Nobody marks
     * themselves, and the main admin is never visible to a client admin, so only staff mark one.
     */
    public function markAsClient(Membership $target, Membership $by, ?CarbonInterface $on = null): LeaverOutcome
    {
        return DB::transaction(function () use ($target, $by, $on): LeaverOutcome {
            [$actor, $locked] = $this->access->lockActorAndTarget($by, $target, ClientPermissions::DEACTIVATE_PEOPLE);

            return $this->mark($locked, 'client', OrderActor::client($actor), User::query()->findOrFail($actor->user_id), $on);
        });
    }

    /** Staff with `Leave:Membership` mark anyone, including a main admin, in a contract they may see. */
    public function markAsStaff(Membership $target, Staff $by, ?CarbonInterface $on = null): LeaverOutcome
    {
        return $this->context->run($target->contract, fn (): LeaverOutcome => DB::transaction(function () use ($target, $by, $on): LeaverOutcome {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $locked = Membership::query()->whereKey($target->getKey())->lockForWrite()->firstOrFail();

            return $this->mark($locked, 'staff', OrderActor::staff($staff), $staff, $on);
        }));
    }

    /**
     * Takes back "left" for the same staff who may mark it, until the person is de-identified. The
     * person stays deactivated (a client admin can reactivate them). Cancelled orders and removed
     * addresses do not come back. Refused if a new main admin has taken the place of a main admin.
     */
    public function undo(Membership $target, Staff $by): void
    {
        $this->context->run($target->contract, fn () => DB::transaction(function () use ($target, $by): void {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $locked = Membership::query()->whereKey($target->getKey())->lockForWrite()->firstOrFail();

            if ($locked->left_on === null) {
                return;
            }

            if ($locked->personal_data_removed_at !== null) {
                throw new LeaverRefused('This person’s name and email were removed, so leaving can’t be undone.');
            }

            if ($locked->is_main_admin && Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->whereKeyNot($locked->getKey())->lockForWrite()->exists()) {
                throw new LeaverRefused('This contract has a new main admin, so this person can’t be brought back as one.');
            }

            $before = $locked->left_on->toDateString();
            $locked->forceFill(['left_on' => null, 'left_by_type' => null])->save();
            AuditRow::write($locked, 'left_undone', $staff, ['left_on' => $before], ['left_on' => null], $locked->contract_id);
        }));
    }

    private function mark(Membership $locked, string $by, OrderActor $actor, Authenticatable $auditor, ?CarbonInterface $on): LeaverOutcome
    {
        $day = $this->day($on);

        if ($locked->left_on !== null) {
            return LeaverOutcome::unchanged();
        }

        // The person's user row comes right after the person, before any audited write, as in removeNow and the purge.
        $user = User::query()->whereKey($locked->user_id)->lockForWrite()->firstOrFail();
        $wasActive = $locked->deactivated_at === null;

        $requests = AllowanceAdjustmentRequest::query()->where('membership_id', $locked->getKey())
            ->where('status', AllowanceAdjustmentRequest::PENDING)->orderBy('id')->lockForWrite()->get();

        $orders = $this->lockOrders($locked);
        $cancel = $orders->filter(fn (OrderDetail $order): bool => $order->wearer_membership_id === $locked->getKey() && in_array($order->state, self::CANCELLED_STATES, true));
        $warehouse = $orders->filter(fn (OrderDetail $order): bool => $order->wearer_membership_id === $locked->getKey() && in_array($order->state, self::WAREHOUSE_STATES, true));

        $locked->forceFill([
            'deactivated_at' => $locked->deactivated_at ?? now(),
            'left_on' => $day->toDateString(),
            'left_by_type' => $by,
            'can_restore' => false,
        ])->save();

        if ($wasActive) {
            MainAdminAlert::afterDeactivating($locked);
        }

        // The first audited write takes the audit chain's head row, as every order action does before
        // it locks accounts (OrderStates::apply, then OrderExits). Locking accounts only after it keeps
        // this one order with theirs, so a leaver and a cancel can't wait on each other.
        $accountIds = $this->reservedAccountIds($cancel);

        if ($accountIds !== []) {
            $this->allowances->lockAccounts($accountIds);
        }

        $user->forceFill(['session_version' => $user->session_version + 1])->save();

        UserInvitation::query()->active()->where('membership_id', $locked->getKey())->lockForWrite()->get()
            ->each(fn (UserInvitation $invitation) => $invitation->forceFill(['revoked_at' => now()])->save());

        foreach ($cancel as $order) {
            $this->exits->leave($order, OrderState::Cancelled, $actor, 'The person left the organisation');
        }

        $rerouted = [];

        foreach ($orders as $order) {
            if ($this->approvals->rerouteIfNoApprover($order)) {
                $rerouted[] = (int) $order->order_id;
            }
        }

        foreach ($requests as $request) {
            $request->forceFill(['status' => AllowanceAdjustmentRequest::DECLINED, 'decided_at' => now(), 'decision_note' => 'The person left the organisation'])->save();
        }

        $addresses = PersonAddress::query()->where('membership_id', $locked->getKey())->orderBy('id')->lockForWrite()->get();
        $addresses->each(fn (PersonAddress $address) => $address->delete());

        $outcome = new LeaverOutcome(
            true,
            $cancel->pluck('order_id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
            $warehouse->pluck('order_id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
            $rerouted,
            $requests->count(),
            $addresses->count(),
        );

        AuditRow::write($locked, 'left', $auditor, [], [
            'left_on' => $day->toDateString(),
            'left_by' => $by,
            'cancelled_orders' => $outcome->cancelledOrders,
            'warehouse_orders' => $outcome->warehouseOrders,
            'rerouted_orders' => $outcome->reroutedOrders,
            'declined_requests' => $outcome->declinedRequests,
            'addresses_removed' => $outcome->addresses,
        ], $locked->contract_id);

        return $outcome;
    }

    /**
     * Locks, in ascending order id, the leaver's open orders and every order with a client step open.
     *
     * @return Collection<int, OrderDetail> keyed by order id
     */
    private function lockOrders(Membership $leaver): Collection
    {
        $ids = OrderDetail::query()->where('wearer_membership_id', $leaver->getKey())
            ->whereIn('state', array_map(fn (OrderState $state): string => $state->value, [...self::CANCELLED_STATES, ...self::WAREHOUSE_STATES]))
            ->pluck('order_id')->map(fn (mixed $id): int => (int) $id)
            ->merge($this->approvals->ordersWaitingOnClient())->unique()->sort()->values();

        $locked = new Collection;

        foreach ($ids as $id) {
            $locked->put($id, $this->states->lock($id));
        }

        return $locked;
    }

    /**
     * @param  Collection<int, OrderDetail>  $orders
     * @return list<int>
     */
    private function reservedAccountIds(Collection $orders): array
    {
        $lineIds = [];

        foreach ($orders as $order) {
            foreach ($this->lines->ofOrder($order->order_id) as $line) {
                $lineIds[] = $line->id;
            }
        }

        if ($lineIds === []) {
            return [];
        }

        return AllowanceEntry::query()->whereIn('order_line_id', $lineIds)->where('type', AllowanceEntry::RESERVE)
            ->distinct()->pluck('allowance_account_id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
    }

    private function dollars(int $cents): string
    {
        return OrderSummary::dollars($cents);
    }

    /** The leaving date: today in Sydney, or an earlier date. Never in the future. */
    private function day(?CarbonInterface $on): CarbonInterface
    {
        $today = Periods::today();
        $day = $on === null ? $today : Periods::date($on);

        if ($day->greaterThan($today)) {
            throw new LeaverRefused('The leaving date can be today or earlier.');
        }

        return $day;
    }
}
