<?php

namespace App\ContractEngine;

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\OrderDetail;
use App\Orders\OrderActor;
use App\Orders\OrderExits;
use App\Orders\OrderStates;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Task G2: how a contract moves through Live, Ending, Suspended and Ended.
 *
 * The status follows the dates of the LIVE version (ContractDates), in Australia/Sydney calendar dates (target()):
 * - `ends_on` (the Contract dates block's `ends_on`, in the live version) is the last day orders are taken. After it the contract is Ended.
 * - Up to ENDING_DAYS before that date the contract is Ending: ordering goes on and people see a banner.
 * - An Ended contract comes back to Live (or Ending) only when a version created after it ended (mayRevive) is live with an
 *   end date of today or later. Staff extend a contract by publishing such a version. A draft changes nothing, and a
 *   version scheduled for later changes nothing before its day.
 * - Suspended is a staff pause. Dates never end a pause, but an end date that has passed still ends the contract.
 * - "End now" is a staff action: Ended at once, with a fresh one-time code. It stays Ended until a newer version extends it.
 *
 * The daily command (`contracts:advance`) settles every contract, and re-sweeps the open orders of every
 * Ended contract: an order awaiting approval or payment is cancelled through OrderExits, so its allowance and stock
 * are released and any card payment is refunded. An order committed at the same moment as the status change is
 * caught by the next run, so no new lock is needed. Orders already approved, sent to the warehouse or
 * shipped carry on to delivery, invoicing and returns.
 *
 * Every status change is a save of the audited Contract model, never a bulk update.
 */
final class ContractLifecycle
{
    /** A contract is "Ending" when its end date is this many days away or fewer. */
    public const ENDING_DAYS = 30;

    /** `ended_reason` values. */
    public const ENDED_BY_STAFF = 'staff';

    public const ENDED_BY_DATE = 'date';

    public const END_PERMISSION = 'End:Contract';

    public const SUSPEND_PERMISSION = 'Suspend:Contract';

    /** The step-up action name for ending a contract. */
    public const END_STEP_UP = 'end-contract';

    /** @var list<OrderState> orders the end of the contract cancels; everything later carries on */
    public const OPEN_ORDER_STATES = [OrderState::AwaitingApproval, OrderState::AwaitingPayment];

    public function __construct(
        private readonly ContractContext $context,
        private readonly OrderStates $states,
        private readonly OrderExits $exits,
        private readonly StepUp $stepUp,
    ) {}

    public static function today(?CarbonImmutable $now = null): string
    {
        return ($now ?? CarbonImmutable::now(TimeWindows::ZONE))->setTimezone(TimeWindows::ZONE)->toDateString();
    }

    /** The status this contract should have on the Sydney date `$today` (Y-m-d), given its live version. Statuses outside the life cycle are returned as they are. */
    public function target(Contract $contract, string $today, ?ContractVersion $live): ContractStatus
    {
        if (! in_array($contract->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Ended], true)) {
            return $contract->status;
        }

        $ends = ContractDates::endsOn($live);
        $soon = $ends !== null && $ends <= CarbonImmutable::parse($today)->addDays(self::ENDING_DAYS)->toDateString();

        if ($contract->status === ContractStatus::Ended) {
            $extended = ($ends === null || $ends >= $today) && $this->mayRevive($live, $contract);

            return match (true) {
                ! $extended => ContractStatus::Ended,
                $soon => ContractStatus::Ending,
                default => ContractStatus::Live,
            };
        }

        return match (true) {
            $ends !== null && $today > $ends => ContractStatus::Ended,
            $contract->status === ContractStatus::Suspended => ContractStatus::Suspended,
            $soon => ContractStatus::Ending,
            default => ContractStatus::Live,
        };
    }

    /**
     * May the live version bring this Ended contract back? Only a version created AFTER it ended: a version scheduled
     * before "End now" never undoes it. A contract that ended because its date passed (`ended_reason` "date") may also
     * come back through a version that was already scheduled and has now started. An unrelated save of the contract
     * (branding, name) changes none of this. A contract that ended before `ended_at` existed has no time, so any live
     * version with a later end date counts.
     */
    private function mayRevive(?ContractVersion $live, Contract $contract): bool
    {
        if ($live === null) {
            return false;
        }

        if ($contract->ended_at === null) {
            return true;
        }

        return $live->created_at->gt($contract->ended_at)
            || ($contract->ended_reason === self::ENDED_BY_DATE && $live->effective_from->gt($contract->ended_at));
    }

    /**
     * Would a version with this end date, starting on this Sydney date (Y-m-d), reopen this Ended contract?
     * Publishing or rolling back after it ended always creates a version newer than `ended_at`, so only the end date decides.
     */
    public function reopens(Contract $contract, ?string $newEnd, string $effectiveOn): bool
    {
        return $contract->status === ContractStatus::Ended && ($newEnd === null || $newEnd >= $effectiveOn);
    }

    /** Reopening a contract that staff ended with "End now" needs the end permission and a fresh code; one that ended by its date does not. */
    public function reopenNeedsEndCode(Contract $contract): bool
    {
        return $contract->status === ContractStatus::Ended && $contract->ended_reason === self::ENDED_BY_STAFF;
    }

    /**
     * Sets the status on a locked contract and keeps `ended_at` and `ended_reason` in step: set when it becomes Ended,
     * cleared when it leaves Ended. The caller saves (one save, one audit entry).
     */
    private function moveTo(Contract $locked, ContractStatus $to, ?string $reason = null): void
    {
        $from = $locked->status;
        $locked->forceFill(['status' => $to]);

        if ($to === ContractStatus::Ended && $from !== ContractStatus::Ended) {
            $locked->forceFill(['ended_at' => now(), 'ended_reason' => $reason]);
        } elseif ($from === ContractStatus::Ended && $to !== ContractStatus::Ended) {
            $locked->forceFill(['ended_at' => null, 'ended_reason' => null]);
        }
    }

    /**
     * Moves a locked contract to the status its dates give. The caller holds the row lock inside a transaction.
     *
     * @return bool true if the status changed
     */
    public function apply(Contract $locked, ?CarbonImmutable $now = null): bool
    {
        $target = $this->target($locked, self::today($now), ContractDates::liveVersion($locked, $now));

        if ($target === $locked->status) {
            return false;
        }

        $this->moveTo($locked, $target, self::ENDED_BY_DATE);
        $locked->save();

        return true;
    }

    /** Settles one contract on its dates, under its row lock. Returns true if its status changed. */
    public function settle(int $contractId, ?CarbonImmutable $now = null): bool
    {
        return DB::transaction(function () use ($contractId, $now): bool {
            $locked = Contract::query()->whereKey($contractId)->lockForWrite()->first();

            return $locked !== null && $this->apply($locked, $now);
        });
    }

    /**
     * The daily run: settles every contract, then cancels the open orders of every Ended one. Safe to repeat.
     *
     * @return array{changed: int, cancelled: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $result = ['changed' => 0, 'cancelled' => 0];
        $ids = Contract::query()->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Ended])->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            try {
                $result['changed'] += $this->settle((int) $id, $now) ? 1 : 0;
                $contract = Contract::query()->find($id);

                if ($contract?->status === ContractStatus::Ended) {
                    $result['cancelled'] += $this->context->run($contract, fn (): int => $this->sweepOpenOrders());
                }
            } catch (Throwable $failed) {
                // One contract's failure never stops the others; the next run tries again.
                report($failed);
            }
        }

        return $result;
    }

    /**
     * Cancels the current contract's orders that wait for approval or payment. Each order is locked and read
     * again first, so an order that moved on in the meantime is left alone.
     *
     * @return int orders cancelled
     */
    public function sweepOpenOrders(): int
    {
        $cancelled = 0;

        foreach (OrderDetail::query()->whereIn('state', self::OPEN_ORDER_STATES)->orderBy('order_id')->pluck('order_id') as $orderId) {
            // One order that fails to leave must not stop the others: report it and carry on.
            try {
                $cancelled += DB::transaction(function () use ($orderId): int {
                    $locked = $this->states->lock((int) $orderId);

                    return in_array($locked->state, self::OPEN_ORDER_STATES, true)
                        && $this->exits->leave($locked, OrderState::Cancelled, OrderActor::system('contract ended'), 'The contract ended') ? 1 : 0;
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $cancelled;
    }

    /**
     * Staff pause the current contract: people may sign in and look, but nobody can order.
     *
     * @throws ContractRulesRefused
     */
    public function suspend(Staff $by): void
    {
        $this->change($by, self::SUSPEND_PERMISSION, function (Contract $locked): void {
            if (! in_array($locked->status, [ContractStatus::Live, ContractStatus::Ending], true)) {
                throw new ContractRulesRefused('Only a live contract can be suspended.');
            }

            $this->moveTo($locked, ContractStatus::Suspended);
            $locked->save();
        });
    }

    /**
     * Staff resume a suspended contract. It goes to Live, then straight to Ending or Ended if its dates say so.
     *
     * @throws ContractRulesRefused
     */
    public function resume(Staff $by): void
    {
        $this->change($by, self::SUSPEND_PERMISSION, function (Contract $locked): void {
            if ($locked->status !== ContractStatus::Suspended) {
                throw new ContractRulesRefused('Only a suspended contract can be resumed.');
            }

            // One save, so one audit entry holds the whole change (Suspended to Live, or straight to Ending or Ended).
            $this->moveTo($locked, ContractStatus::Live);
            $this->apply($locked);
            $locked->save();
        });
    }

    /**
     * Staff end the current contract now. Needs a fresh one-time code, confirmed by the screen for `END_STEP_UP`
     * and this contract (RecycleBin::target). The open orders are cancelled at once; the daily run catches any later one.
     * To end on a later date, staff change the end date in the contract rules and publish.
     *
     * @return int orders cancelled
     *
     * @throws ContractRulesRefused
     */
    public function endNow(Staff $by): int
    {
        $this->change($by, self::END_PERMISSION, function (Contract $locked): void {
            if (! in_array($locked->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended], true)) {
                throw new ContractRulesRefused('Only a live or suspended contract can be ended.');
            }

            if (! $this->stepUp->consume(StaffRoles::GUARD, self::END_STEP_UP, RecycleBin::target($locked))) {
                throw new ContractRulesRefused('Enter a fresh code from your authenticator app to end the contract. A code works once, for one contract.');
            }

            $this->moveTo($locked, ContractStatus::Ended, self::ENDED_BY_STAFF);
            $locked->save();
        });

        return $this->sweepOpenOrders();
    }

    /**
     * Runs a staff change on the locked current contract, after the permission check, in one transaction.
     *
     * @param  \Closure(Contract): void  $change
     */
    private function change(Staff $by, string $permission, \Closure $change): void
    {
        DB::transaction(function () use ($by, $permission, $change): void {
            StaffActor::require($by, $permission);
            $change(Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail());
        });
    }
}
