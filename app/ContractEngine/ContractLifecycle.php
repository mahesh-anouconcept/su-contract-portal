<?php

namespace App\ContractEngine;

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\OrderDetail;
use App\Orders\OrderActor;
use App\Orders\OrderExits;
use App\Orders\OrderStates;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Task G2: how a contract moves through Live, Ending, Suspended and Ended.
 *
 * The status follows the dates, in Australia/Sydney calendar dates (target()):
 * - `ends_on` is the last day orders are taken. After it the contract is Ended.
 * - Up to ENDING_DAYS before `ends_on` the contract is Ending: ordering goes on and people see a banner.
 * - Moving `ends_on` later, or clearing it, brings Ending and Ended back to Live.
 * - Suspended is a staff pause. Dates never end a pause, but an end date that has passed still ends the contract.
 *
 * The daily command (`contracts:advance`) settles every contract, and re-sweeps the open orders of every
 * Ended contract: an order awaiting approval or payment is cancelled through OrderExits, so its allowance is
 * released and any card payment is refunded. An order committed at the same moment as the status change is
 * caught by the next run, so no new lock is needed. Orders already approved, sent to the warehouse or
 * shipped carry on to delivery, invoicing and returns.
 *
 * Every status change is a save of the audited Contract model, never a bulk update. Staff actions (end,
 * suspend, resume) re-check the permission, and ending needs a fresh one-time code.
 */
final class ContractLifecycle
{
    /** A contract is "Ending" when its end date is this many days away or fewer. */
    public const ENDING_DAYS = 30;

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

    /** The status this contract should have on the Sydney date `$today` (Y-m-d). Statuses outside the life cycle are returned as they are. */
    public function target(Contract $contract, string $today): ContractStatus
    {
        if (! in_array($contract->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Ended], true)) {
            return $contract->status;
        }

        $ends = $contract->ends_on?->toDateString();

        return match (true) {
            $ends !== null && $today > $ends => ContractStatus::Ended,
            $contract->status === ContractStatus::Suspended => ContractStatus::Suspended,
            $ends !== null && $ends <= CarbonImmutable::parse($today)->addDays(self::ENDING_DAYS)->toDateString() => ContractStatus::Ending,
            default => ContractStatus::Live,
        };
    }

    /**
     * Moves a locked contract to the status its dates give. The caller holds the row lock inside a transaction.
     *
     * @return bool true if the status changed
     */
    public function apply(Contract $locked, ?CarbonImmutable $now = null): bool
    {
        $target = $this->target($locked, self::today($now));

        if ($target === $locked->status) {
            return false;
        }

        $locked->forceFill(['status' => $target])->save();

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
            $cancelled += DB::transaction(function () use ($orderId): int {
                $locked = $this->states->lock((int) $orderId);

                return in_array($locked->state, self::OPEN_ORDER_STATES, true)
                    && $this->exits->leave($locked, OrderState::Cancelled, OrderActor::system('contract ended'), 'The contract ended') ? 1 : 0;
            });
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

            $locked->forceFill(['status' => ContractStatus::Suspended])->save();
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
            $locked->forceFill(['status' => ContractStatus::Live]);
            $this->apply($locked);
            $locked->save();
        });
    }

    /**
     * Staff set the last day of the current contract (today or later, Sydney date). Needs a fresh one-time
     * code, confirmed by the screen for `END_STEP_UP` and this contract (RecycleBin::target).
     *
     * @param  string  $endsOn  Y-m-d
     *
     * @throws ContractRulesRefused
     */
    public function end(string $endsOn, Staff $by): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endsOn) !== 1 || CarbonImmutable::createFromFormat('Y-m-d', $endsOn) === false || $endsOn < self::today()) {
            throw new ContractRulesRefused('Choose today or a later date.');
        }

        $this->change($by, self::END_PERMISSION, function (Contract $locked) use ($endsOn): void {
            if (! in_array($locked->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended], true)) {
                throw new ContractRulesRefused('Only a live or suspended contract can be ended.');
            }

            if ($locked->starts_on !== null && $endsOn <= $locked->starts_on->toDateString()) {
                throw new ContractRulesRefused('The end date must be after the start date.');
            }

            if (! $this->stepUp->consume(StaffRoles::GUARD, self::END_STEP_UP, RecycleBin::target($locked))) {
                throw new ContractRulesRefused('Enter a fresh code from your authenticator app to end the contract. A code works once, for one contract.');
            }

            // One save, so one audit entry holds the new date and the new status.
            $locked->forceFill(['ends_on' => $endsOn]);
            $this->apply($locked);
            $locked->save();
            $this->writeEndDateToParts($endsOn);
        });
    }

    /**
     * Keeps the Contract dates block in step with the column, so the next save of Basic info does not undo the date.
     */
    private function writeEndDateToParts(string $endsOn): void
    {
        $part = ContractPart::query()->where('part', ContractPartName::BasicInfo->value)->lockForWrite()->first();

        if ($part === null) {
            return;
        }

        $blocks = $part->blocks;

        foreach ($blocks as $index => $block) {
            if (($block['type'] ?? null) === 'contract_dates') {
                $blocks[$index]['data']['ends_on'] = $endsOn;
            }
        }

        try {
            $part->forceFill(['blocks' => $blocks])->save();
        } catch (ValidationException $invalid) {
            throw new ContractRulesRefused((string) collect($invalid->errors())->flatten()->first());
        }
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
