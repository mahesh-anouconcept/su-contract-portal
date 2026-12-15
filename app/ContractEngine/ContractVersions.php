<?php

namespace App\ContractEngine;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\OrderDetail;
use App\Orders\OrderingWindow;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;
use OwenIt\Auditing\Events\AuditCustom;

/**
 * Contract versions in the current contract: publishing (freezing the contract's parts), the live
 * version, and pinning each order to the version it was placed under.
 *
 * - Versions are numbered 1, 2, 3 per contract and never change once written.
 * - A version starts at the beginning of its effective date in Australia/Sydney (today or later).
 * - The live version is the highest-numbered one that has started. So a newer version replaces
 *   an older one, even one still scheduled for a later date.
 * - Every reader of an order's rules (approval, back orders, returns, invoices) takes the order's
 *   own version through forOrder(), never the live one.
 */
final class ContractVersions
{
    public const PUBLISH_PERMISSION = 'Publish:Contract';

    public const VIEW_PERMISSION = 'ViewAny:ContractVersion';

    public const ROLL_BACK_PERMISSION = 'RollBack:Contract';

    public function __construct(private readonly ContractContext $context, private readonly ClientAccess $access) {}

    /**
     * Freezes the given parts as the contract's next version.
     *
     * @param  array<mixed>  $parts  part => blocks, as task 8's contract parts hold them
     * @param  array<mixed>  $windows  time window settings; missing ones take the defaults
     * @param  string  $effectiveOn  a date (Y-m-d) in Australia/Sydney, today or later
     */
    public function publish(array $parts, array $windows, string $effectiveOn, AllowanceMode $allowanceMode, Staff $by): ContractVersion
    {
        return DB::transaction(function () use ($parts, $windows, $effectiveOn, $allowanceMode, $by): ContractVersion {
            $actor = StaffActor::require($by, self::PUBLISH_PERMISSION);
            // The contract row lock makes publishes in one contract run one after the other, so numbers never clash.
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            // An ended contract may get a new version: that is how staff extend it (G2).
            if ($contract->status === ContractStatus::Archived) {
                throw new ContractRulesRefused('This contract is archived, so it can’t get a new version.');
            }

            $snapshot = ContractSnapshot::make($parts, $windows);
            $this->guardEndDate($snapshot, $effectiveOn, $actor, $contract);

            return $this->write($snapshot, $this->startOfSydneyDay($effectiveOn), $allowanceMode, $actor);
        });
    }

    /**
     * Rolls the contract back by publishing a copy of an older version's snapshot as the next
     * version. Nothing is rewritten: the old versions stay as they were, orders keep the version
     * they were placed under, and the new version's audit trail names the version it copies.
     * Only a version of the current contract can be copied.
     *
     * @internal Call ContractPublisher::rollBack(): it runs the publish checks and releases held invitations.
     *
     * @param  string  $effectiveOn  a date (Y-m-d) in Australia/Sydney, today or later
     * @param  string|null  $reason  why staff rolled back; kept in the audit entry
     */
    public function rollBackTo(ContractVersion $target, string $effectiveOn, Staff $by, ?string $reason = null): ContractVersion
    {
        return DB::transaction(function () use ($target, $effectiveOn, $by, $reason): ContractVersion {
            // A roll back publishes a new version, so it needs both permissions. Call it through ContractPublisher::rollBack(), which re-checks the old snapshot first.
            StaffActor::require($by, self::PUBLISH_PERMISSION);
            $actor = StaffActor::require($by, self::ROLL_BACK_PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            if ($contract->status === ContractStatus::Archived) {
                throw new ContractRulesRefused('This contract is archived, so it can’t get a new version.');
            }

            $source = ContractVersion::query()->whereKey($target->getKey())->first()
                ?? throw new ContractRulesRefused('That version isn’t one of this contract’s.');

            $this->guardEndDate($source->snapshot, $effectiveOn, $actor, $contract);
            $version = $this->write($source->snapshot, $this->startOfSydneyDay($effectiveOn), $source->allowance_mode, $actor);

            $version->auditEvent = 'rolled_back';
            $version->isCustomEvent = true;
            $version->auditCustomOld = [];
            $version->auditCustomNew = ['copied_from_version' => $source->number, 'new_version' => $version->number, ...($reason === null ? [] : ['reason' => $reason])];
            Event::dispatch(new AuditCustom($version));

            return $version;
        });
    }

    /**
     * A publish or roll back can end a contract by moving its end date, so the date is checked here, for both:
     * it can't be before the day the version starts (Sydney). Moving it earlier than the newest version's (or setting
     * one where there was none) needs the End:Contract permission AND a fresh one-time code for `END_STEP_UP`, exactly
     * as "End now" does: a permission alone is not enough. Reopening a contract that staff ended with "End now" needs the same permission and code.
     *
     * @param  array<mixed>  $snapshot
     * @param  string  $effectiveOn  a Sydney date (Y-m-d)
     *
     * @throws ContractRulesRefused
     * @throws AuthorizationException
     */
    private function guardEndDate(array $snapshot, string $effectiveOn, Staff $by, Contract $contract): void
    {
        $new = ContractDates::endsIn($snapshot);

        if ($new !== null && $new < $effectiveOn) {
            throw new ContractRulesRefused('The end date can’t be before the day this version starts.');
        }

        $lifecycle = app(ContractLifecycle::class);
        $reopensStaffEnded = $lifecycle->reopens($contract, $new, $effectiveOn) && $lifecycle->reopenNeedsEndCode($contract);

        if (! $reopensStaffEnded && ($new === null || ! $this->endMovesEarlier($new))) {
            return;
        }

        try {
            StaffActor::require($by, ContractLifecycle::END_PERMISSION);
        } catch (AuthorizationException) {
            throw new AuthorizationException($reopensStaffEnded ? 'This contract was ended by staff, so reopening it needs the permission to end a contract.' : 'Moving the end date earlier can end the contract, so it needs the permission to end a contract.');
        }

        if (! app(StepUp::class)->consume(StaffRoles::GUARD, ContractLifecycle::END_STEP_UP, RecycleBin::target($contract))) {
            throw new ContractRulesRefused($reopensStaffEnded
                ? 'This contract was ended by staff, so reopening it needs a fresh code from your authenticator app. A code works once, for one contract.'
                : 'Moving the end date earlier can end the contract, so enter a fresh code from your authenticator app. A code works once, for one contract.');
        }
    }

    /**
     * Would a version with this end date end the contract sooner than its newest version does (scheduled ones
     * included), or give a contract that had no end date one? False before the first version.
     */
    public function endMovesEarlier(?string $newEnd): bool
    {
        $newest = ContractVersion::query()->orderByDesc('number')->first();

        if ($newEnd === null || $newest === null) {
            return false;
        }

        $current = ContractDates::endsOn($newest);

        return $current === null || $newEnd < $current;
    }

    /**
     * Writes the next version row, under the contract lock the caller holds.
     *
     * @param  array<mixed>  $snapshot
     */
    private function write(array $snapshot, CarbonImmutable $effectiveFrom, AllowanceMode $allowanceMode, Staff $actor): ContractVersion
    {
        $version = new ContractVersion;
        $version->forceFill([
            'number' => (int) ContractVersion::query()->max('number') + 1,
            'effective_from' => $effectiveFrom,
            'allowance_mode' => $allowanceMode,
            'published_by' => $actor->getKey(),
            'published_at' => now(),
            'snapshot' => $snapshot,
        ])->save();

        app(OrderingWindow::class)->forget();
        DB::afterCommit(function (): void {
            $this->access->forgetCeilings();
            app(OrderingWindow::class)->forget();
        });

        return $version;
    }

    /** The version in force at the given time (now by default), or null before the first starts. */
    public function live(?DateTimeInterface $at = null): ?ContractVersion
    {
        return ContractVersion::query()->liveAt($at)->first();
    }

    /**
     * The live version if it asks for its allowance changes to apply now; 12A's daily job posts
     * them once, keyed by the version, when it goes live. A future-dated version waits until then.
     */
    public function allowanceChangesDueNow(): ?ContractVersion
    {
        $live = $this->live();

        return $live?->allowance_mode === AllowanceMode::ApplyNow ? $live : null;
    }

    /**
     * Pins a newly placed order to the live version, with the checkout field values checked
     * against that version. Called by checkout (13A) inside its order transaction, for the
     * signed-in person placing the order.
     *
     * The order must be in the current contract (Lunar's order model is contract-scoped, and
     * order_details has a same-contract foreign key to it). $checkoutKey is the idempotency key of
     * the checkout, unique per contract. $version is the version checkout priced the lines under;
     * when null the live one is read.
     *
     * @param  array<mixed>  $checkoutFields  field key => value, as sent by the browser
     */
    public function pinOrder(int $orderId, array $checkoutFields, ?string $checkoutKey = null, ?ContractVersion $version = null): OrderDetail
    {
        $orderer = $this->access->current();

        if ($orderer === null || ! ($this->access->can($orderer, ClientPermissions::ORDER_OWN) || $this->access->can($orderer, ClientPermissions::ORDER_FOR_OTHERS))) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return DB::transaction(function () use ($orderId, $checkoutFields, $checkoutKey, $version): OrderDetail {
            $version ??= $this->live() ?? throw new ContractRulesRefused('Your contract isn’t ready for orders yet.');
            $values = CheckoutFields::validate($version, $checkoutFields);

            if (! Order::query()->whereKey($orderId)->exists() || OrderDetail::query()->where('order_id', $orderId)->exists()) {
                throw new ContractRulesRefused('This order already has its contract terms.');
            }

            $detail = new OrderDetail;
            $detail->forceFill([
                'order_id' => $orderId,
                'contract_version_id' => $version->getKey(),
                'checkout_fields' => $values,
                'checkout_key' => $checkoutKey,
            ]);

            try {
                $detail->save();
            } catch (UniqueConstraintViolationException $failed) {
                throw new ContractRulesRefused('This order already has its contract terms.', previous: $failed);
            }

            return $detail;
        });
    }

    /** The version an order was placed under. Another contract's order reads as not found. */
    public function forOrder(int $orderId): ContractVersion
    {
        $detail = OrderDetail::query()->with('version')->where('order_id', $orderId)->firstOrFail();

        return $detail->version;
    }

    private function startOfSydneyDay(string $date): CarbonImmutable
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, TimeWindows::ZONE)
            : false;

        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new ContractRulesRefused('Choose the date this version starts.');
        }

        if ($day->lt(CarbonImmutable::now(TimeWindows::ZONE)->startOfDay())) {
            throw new ContractRulesRefused('A new version can start today or later, not in the past.');
        }

        return $day->utc();
    }
}
