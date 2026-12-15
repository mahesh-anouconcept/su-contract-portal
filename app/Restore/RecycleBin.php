<?php

namespace App\Restore;

use App\Auth\ClientMembership;
use App\Auth\RestoreGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Auth\SuperAdminFloor;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Invoicing\Billables;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Contracts\ContractOwned;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\PersonAddress;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The recycle bin: restoring soft-deleted client records, rebuilding one from its audit history,
 * and archiving or un-archiving a contract. Task 19 plan, revision 1.
 *
 * - Staff need the `restore.any` gate (a super admin, or an audited grant), re-read under the
 *   staff-access lock. A client needs to be the active main admin holding `can_restore`, re-read
 *   under a row lock, in their own contract.
 * - Every serious action needs a fresh one-time code from StepUp, for its own action name and for
 *   the exact record: the target is `morph_class:id`, so a code for one record can't be used for
 *   another, and a restore code can't rebuild, archive or un-archive.
 * - Staff reach another contract only by setting the context from the record's stored contract id
 *   (one query-builder read of that single column), then reading the record again inside that
 *   contract's scope under a row lock. Nothing here removes the contract scope.
 * - A record whose parent is still deleted is not restored. People come back deactivated.
 * - Nothing here deletes a row for good.
 */
final class RecycleBin
{
    public const RESTORE = 'restore';

    public const REBUILD_AUDIT = 'rebuild-audit';

    public const DELETE_CONTRACT = 'delete-contract';

    public const RESTORE_ARCHIVE = 'restore-archive';

    /**
     * The kinds of record the recycle bin handles. Models other tasks add (addresses, orders'
     * non-money parts, and so on) join this list in their own task; money and ledger rows never do.
     *
     * @var list<class-string<Model&ContractOwned&Recoverable>>
     */
    public const TYPES = [
        Account::class,
        ClientRole::class,
        Membership::class,
        UserInvitation::class,
        ContractProduct::class,
        ContractProductVariant::class,
        PersonAddress::class,
    ];

    public function __construct(
        private readonly StepUp $stepUp,
        private readonly ContractContext $context,
        private readonly AuditRebuild $rebuild,
    ) {}

    /** The step-up target for one record: its type and id. */
    public static function target(Model $record): string
    {
        return $record->getMorphClass().':'.$record->getKey();
    }

    /**
     * @return list<class-string<Model&ContractOwned&Recoverable>>
     */
    public static function clientTypes(): array
    {
        return array_values(array_filter(self::TYPES, fn (string $class): bool => $class::clientMayRestore()));
    }

    /**
     * @param  list<class-string<Model&ContractOwned&Recoverable>>  $allowed
     * @return class-string<Model&ContractOwned&Recoverable>
     */
    private static function resolveType(string $type, array $allowed): string
    {
        return in_array($type, $allowed, true) ? $type : throw new RestoreRefused('That kind of record can’t be restored here.');
    }

    // ---- restore ---------------------------------------------------------------------------

    /** Staff restore: any contract, with `restore.any` and a fresh code for this record. */
    public function restoreAsStaff(string $type, int $id, Staff $by): void
    {
        $class = self::resolveType($type, self::TYPES);

        DB::transaction(function () use ($class, $id, $by): void {
            $actor = $this->staffActor($by);

            $this->inRecordsContract($class, $id, $actor, function () use ($class, $id): void {
                $this->lockContractForAccount($class);
                $this->performRestore($this->lockTrashed($class, $id), StaffRoles::GUARD, null);
            });
        });
    }

    /** Client restore: the contract's own main admin holding `can_restore`, in their own contract only. */
    public function restoreAsClient(string $type, int $id, Membership $by): void
    {
        $class = self::resolveType($type, self::clientTypes());

        DB::transaction(function () use ($class, $id, $by): void {
            $actor = $this->clientActor($by);
            $this->lockContractForAccount($class);
            $this->performRestore($this->lockTrashed($class, $id), 'web', $actor);
        });
    }

    /**
     * An account comes back into the tree, so a restore takes the contract row before the account row, as
     * AccountTree and AccountLock do: a branch added or moved in flight finishes first.
     *
     * @param  class-string<Model>  $class
     */
    private function lockContractForAccount(string $class): void
    {
        if ($class === Account::class) {
            Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
        }
    }

    /**
     * @param  Model&ContractOwned&Recoverable  $record
     */
    private function performRestore(Model $record, string $guard, ?Membership $by): void
    {
        foreach ($record->restoreParents() as $parent) {
            if ($parent !== null && method_exists($parent, 'trashed') && $parent->trashed()) {
                throw new RestoreRefused('This belongs to something that is still deleted. Restore that first, with its own code.');
            }
        }

        $record->checkRestore($by);
        $this->consume($guard, self::RESTORE, self::target($record), 'restore');
        $record->prepareRestore();
        RestoreAuditValues::remember($record);

        try {
            $record->restore();
            $record->afterRestore();
        } catch (UniqueConstraintViolationException) {
            throw new RestoreRefused('Restoring this would clash with a live record that uses the same name or person. Change or remove that one first.');
        } finally {
            RestoreAuditValues::forget($record);
        }
    }

    // ---- rebuild from audit ----------------------------------------------------------------

    /**
     * What a rebuild would change, as field => [now, then]. Read only, so it asks for no code.
     *
     * @return array<string, array{mixed, mixed}>
     */
    public function previewRebuild(string $type, int $id, Carbon $asOf, Staff $by): array
    {
        $class = self::resolveType($type, self::TYPES);

        // A read: no row lock and no staff-access lock, so showing the preview never blocks a write.
        return DB::transaction(function () use ($class, $id, $asOf, $by): array {
            $actor = $this->staffActor($by, lock: false);

            return $this->inRecordsContract($class, $id, $actor, fn (): array => $this->rebuild->changes($this->lockAny($class, $id, lock: false), $asOf));
        });
    }

    /**
     * Writes the allow-listed values the record had at $asOf as a new, audited change. History
     * is never edited.
     *
     * @return array<string, array{mixed, mixed}> what changed, as field => [before, after]
     */
    public function rebuildFromAudit(string $type, int $id, Carbon $asOf, Staff $by): array
    {
        $class = self::resolveType($type, self::TYPES);

        return DB::transaction(function () use ($class, $id, $asOf, $by): array {
            $actor = $this->staffActor($by);

            return $this->inRecordsContract($class, $id, $actor, function () use ($class, $id, $asOf): array {
                $record = $this->lockAny($class, $id);
                $changes = $this->rebuild->changes($record, $asOf);

                if ($changes === []) {
                    throw new RestoreRefused('The record already matches how it was at that time.');
                }

                $this->consume(StaffRoles::GUARD, self::REBUILD_AUDIT, self::target($record), 'rebuild');
                try {
                    $record->forceFill(array_map(fn (array $pair): mixed => $pair[1], $changes))->save();
                } catch (UniqueConstraintViolationException) {
                    throw new RestoreRefused('Rebuilding this would clash with a live record that uses the same name. Change or remove that one first.');
                }

                return $changes;
            });
        });
    }

    // ---- contract archive ------------------------------------------------------------------

    /** "Delete contract" means archive: the contract and its data are hidden and nothing is removed. */
    public function archiveContract(Contract $contract, Staff $by): void
    {
        DB::transaction(function () use ($contract, $by): void {
            $actor = $this->staffActor($by);
            $this->assertMaySee($actor, $contract->getKey());
            $locked = Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();

            if ($locked->status === ContractStatus::Archived) {
                throw new RestoreRefused('This contract is already archived.');
            }

            $this->assertNothingStranded($locked);
            $this->consume(StaffRoles::GUARD, self::DELETE_CONTRACT, self::target($locked), 'archive');
            $locked->forceFill([
                'archived_from' => $locked->status->value,
                'archived_at' => now(),
                'status' => ContractStatus::Archived,
            ])->save();
        });
    }

    /**
     * Task G2: archiving hides a contract and stops its billing, so it is refused while orders are still on
     * their way, delivered orders are not yet billed or a draft invoice is unsent. End the contract, let the orders finish, bill, then archive.
     */
    private function assertNothingStranded(Contract $contract): void
    {
        $this->context->run($contract, function (): void {
            // A Draft order never stays: Checkout writes it and OrderSubmission moves it on inside one transaction, so none can be left here.
            $closed = [OrderState::Delivered, OrderState::Rejected, OrderState::ApprovalExpired, OrderState::PaymentExpired, OrderState::Cancelled];

            if (OrderDetail::query()->whereNotIn('state', $closed)->exists()) {
                throw new RestoreRefused('This contract still has open orders. Let them finish or cancel them first.');
            }

            if (app(Billables::class)->hasUnbilled()) {
                throw new RestoreRefused('This contract has delivered orders that are not invoiced yet. Run the invoices first.');
            }

            if (Invoice::query()->where('status', Invoice::DRAFT)->exists()) {
                throw new RestoreRefused('Send or discard its draft invoices first.');
            }
        });
    }

    /** Brings an archived contract back in the status it had before. */
    public function restoreArchivedContract(Contract $contract, Staff $by): void
    {
        DB::transaction(function () use ($contract, $by): void {
            $actor = $this->staffActor($by);
            $this->assertMaySee($actor, $contract->getKey());
            $locked = Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();

            if ($locked->status !== ContractStatus::Archived) {
                throw new RestoreRefused('This contract is not archived.');
            }

            $this->consume(StaffRoles::GUARD, self::RESTORE_ARCHIVE, self::target($locked), 'restore the archive');
            $before = ContractStatus::tryFrom((string) $locked->archived_from);
            $locked->forceFill([
                'status' => $before === null || $before === ContractStatus::Archived ? ContractStatus::Draft : $before,
                'archived_from' => null,
                'archived_at' => null,
            ])->save();
        });
    }

    // ---- shared guards ---------------------------------------------------------------------

    /** Task 11A: a staff member may only act on a contract they may see. */
    private function assertMaySee(Staff $actor, int $contractId): void
    {
        if (! StaffContracts::allows($actor, $contractId)) {
            throw new RestoreRefused('That contract can’t be found.');
        }
    }

    /**
     * The signed-in staff member, re-read under the staff-access lock: must still pass `restore.any`.
     */
    private function staffActor(Staff $by, bool $lock = true): Staff
    {
        if ($lock) {
            SuperAdminFloor::lock();
        }

        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! RestoreGrants::allows($fresh)) {
            throw new RestoreRefused('You aren’t allowed to restore. Ask a super admin.');
        }

        return $fresh;
    }

    /**
     * The signed-in client person, re-read under a row lock: the active main admin of the current
     * contract, with MFA and the restore flag, in a contract that is open.
     */
    private function clientActor(Membership $by): Membership
    {
        $user = Auth::guard('web')->user();
        $signedIn = $user instanceof User && $by->user_id === $user->getKey() && $by->contract_id === $this->context->id();
        $fresh = $signedIn ? Membership::query()->whereKey($by->getKey())->lockForWrite()->first() : null;

        $allowed = $fresh !== null
            && $fresh->isActive() && $fresh->is_main_admin && $fresh->can_restore
            && filled($user->getAppAuthenticationSecret())
            && ClientMembership::openContractOf($user)?->getKey() === $fresh->contract_id;

        if (! $allowed) {
            throw new RestoreRefused('You aren’t allowed to restore.');
        }

        /** @var Membership $fresh */
        return $fresh;
    }

    /**
     * Runs $work inside the contract that stores this record, then reads the record again there.
     * The one unscoped read is the record's own contract id, by key, as a plain query-builder lookup.
     *
     * @template T
     *
     * @param  class-string<Model>  $class
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inRecordsContract(string $class, int $id, Staff $actor, \Closure $work): mixed
    {
        $model = new $class;
        $contractId = DB::table($model->getTable())->where($model->getKeyName(), $id)->value('contract_id');
        $contract = $contractId === null ? null : Contract::query()->find($contractId);

        // A contract the staff member may not see is "not in the bin": the same answer as a missing record.
        if ($contract === null || ! StaffContracts::allows($actor, $contract->getKey())) {
            throw new RestoreRefused('That record isn’t in the recycle bin.');
        }

        if ($contract->status === ContractStatus::Archived) {
            throw new RestoreRefused('This contract is archived. Restore the archive first.');
        }

        if ($contract->status === ContractStatus::Ended) {
            throw new RestoreRefused('This contract has ended. Nothing in it can be restored.');
        }

        return $this->context->run($contract, $work);
    }

    /**
     * @param  class-string<Model&ContractOwned&Recoverable>  $class
     * @return Model&ContractOwned&Recoverable
     */
    private function lockTrashed(string $class, int $id): Model
    {
        $record = $class::onlyTrashed()->whereKey($id)->lockForWrite()->first();

        return $record instanceof ContractOwned && $record instanceof Recoverable
            ? $record
            : throw new RestoreRefused('That record isn’t in the recycle bin.');
    }

    /**
     * @param  class-string<Model&ContractOwned&Recoverable>  $class
     * @return Model&ContractOwned&Recoverable
     */
    private function lockAny(string $class, int $id, bool $lock = true): Model
    {
        $query = $class::withTrashed()->whereKey($id);
        $record = ($lock ? $query->lockForWrite() : $query)->first();

        return $record instanceof ContractOwned && $record instanceof Recoverable
            ? $record
            : throw new RestoreRefused('That record isn’t here.');
    }

    private function consume(string $guard, string $action, string $target, string $verb): void
    {
        if (! $this->stepUp->consume($guard, $action, $target)) {
            throw new RestoreRefused("Enter a fresh code from your authenticator app to {$verb}. A code works once, for one record.");
        }
    }
}
