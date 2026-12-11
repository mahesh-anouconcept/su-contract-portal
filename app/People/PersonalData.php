<?php

namespace App\People;

use App\Allowances\Periods;
use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Enums\OrderState;
use App\Enums\RefundStatus;
use App\Invoicing\InvoicePayments;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\PersonAddress;
use App\Models\RefundRequest;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Personal data of people who left (Task 11C, retention decided 11/12/2026).
 *
 * - 90 days after `left_on`: the person's saved addresses are deleted for good.
 * - 2 years after `left_on`: the person is de-identified. The name becomes "[removed]", the email
 *   becomes `leaver-{user id}@removed.invalid`, and the password and app code are cleared.
 * - "Remove personal data now" does the second step early, for a staff member holding
 *   `Erase:Membership` with a fresh one-time code. It frees the email address.
 *
 * Never touched: orders, the allowance ledger, refunds and invoices (kept at least 5 years as tax
 * records), and old audit rows (append-only: they cannot be redacted; the privacy notice says so).
 * A person is never de-identified while they have an open order, an unpaid invoice or an unfinished
 * refund or return, or while another live membership uses the same sign-in.
 *
 * The audit rows written here carry the contract and field names only, never a name or an email.
 * Owen-it's own audit is switched off for these saves (it would record the old name), and the
 * explicit row is written inside the same transaction, so the chain stays valid and a failed audit
 * undoes the change.
 */
final class PersonalData
{
    public const ERASE_PERMISSION = 'Erase:Membership';

    public const STEP_UP = 'leaver_erase';

    public const ADDRESS_DAYS = 90;

    public const IDENTITY_YEARS = 2;

    public function __construct(
        private readonly StepUp $stepUp,
        private readonly ContractContext $context,
    ) {}

    /** The step-up target for one person. */
    public static function target(Membership $person): string
    {
        return 'membership:'.$person->getKey();
    }

    /**
     * Why this person's name and email must stay for now (plain language). Empty means they may go.
     * An invoice belongs to a contract, not a person. It counts for this person when it is a draft, or
     * sent with money still owed, and it bills one of their orders (as wearer or buyer). Credit notes,
     * void and discarded invoices, and paid invoices never block.
     *
     * @return list<string>
     */
    public function blockers(Membership $person): array
    {
        $blockers = [];
        $closed = array_map(fn (OrderState $state): string => $state->value, [
            OrderState::Draft, OrderState::Delivered, OrderState::Rejected, OrderState::ApprovalExpired, OrderState::PaymentExpired, OrderState::Cancelled,
        ]);
        $theirs = fn () => OrderDetail::query()->where(fn ($who) => $who->where('wearer_membership_id', $person->getKey())->orWhere('buyer_membership_id', $person->getKey()));

        if ($theirs()->whereNotIn('state', $closed)->exists()) {
            $blockers[] = 'This person still has an open order.';
        }

        if (RefundRequest::query()->whereIn('order_id', $theirs()->select('order_id'))->where('status', '!=', RefundStatus::Done->value)
            ->whereNull('alternative_refund_recorded_at')->exists()) {
            $blockers[] = 'A refund for this person’s orders is not finished.';
        }

        if (OrderReturn::query()->whereIn('order_id', $theirs()->select('order_id'))->whereIn('status', OrderReturn::OPEN)->exists()) {
            $blockers[] = 'A return for this person’s orders is not finished.';
        }

        $unpaid = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->whereIn('status', [Invoice::DRAFT, Invoice::SENT])
            ->whereHas('lines', fn ($lines) => $lines->whereIn('order_id', $theirs()->select('order_id')))->get()
            ->contains(fn (Invoice $invoice): bool => $invoice->isDraft() || InvoicePayments::balance($invoice) > 0);

        if ($unpaid) {
            $blockers[] = 'An unpaid invoice includes this person’s orders.';
        }

        return $blockers;
    }

    /**
     * Staff "Remove personal data now". Needs `Erase:Membership` and a fresh code for this person.
     * Refused (before the code is used) unless the person has left and nothing blocks it.
     */
    public function removeNow(Membership $target, Staff $by): void
    {
        $this->context->run($target->contract, fn () => DB::transaction(function () use ($target, $by): void {
            $staff = StaffActor::assert($by, self::ERASE_PERMISSION);
            $locked = Membership::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();

            if ($locked->left_on === null) {
                throw new LeaverRefused('Only a person who has left can have their personal data removed.');
            }

            if ($locked->personal_data_removed_at !== null) {
                throw new LeaverRefused('This person’s personal data is already removed.');
            }

            if ($this->hasOtherLiveMembership($locked)) {
                throw new LeaverRefused('This person’s sign-in is used by another place, so it can’t be removed.');
            }

            $blockers = $this->blockers($locked);

            if ($blockers !== []) {
                throw new LeaverRefused($blockers[0]);
            }

            if (! $this->stepUp->consume(StaffRoles::GUARD, self::STEP_UP, self::target($locked))) {
                throw new LeaverRefused('Enter a fresh code from your authenticator app to remove personal data. A code works once, for one person.');
            }

            $this->deleteAddresses($locked, $staff);
            $this->identify($locked, $user, $staff);
        }));
    }

    /**
     * The daily job for the current contract: addresses at 90 days, identity at 2 years. Does at
     * most $limit people per step, oldest first, and does nothing twice. Returns the people
     * whose addresses were deleted and who were de-identified.
     *
     * @return array{addresses: int, people: int}
     */
    public function purgeDue(int $limit = 200): array
    {
        $today = Periods::today();
        $done = ['addresses' => 0, 'people' => 0];

        $addressDue = Membership::query()->whereNotNull('left_on')->whereDate('left_on', '<=', $today->subDays(self::ADDRESS_DAYS)->toDateString())
            ->whereHas('addresses', fn ($query) => $query->withTrashed())->orderBy('id')->limit($limit)->pluck('id');

        foreach ($addressDue as $id) {
            DB::transaction(function () use ($id, &$done): void {
                $person = Membership::query()->whereKey($id)->lockForUpdate()->first();

                if ($person !== null && $person->left_on !== null && $this->deleteAddresses($person, null) > 0) {
                    $done['addresses']++;
                }
            });
        }

        // People who are blocked (an open order, an unfinished refund) stay due and are skipped each day.
        // Page by id, so the ones behind them are still reached; stop once $limit people are done.
        $after = 0;

        while ($done['people'] < $limit) {
            $page = Membership::query()->whereNotNull('left_on')->whereNull('personal_data_removed_at')
                ->whereDate('left_on', '<=', $today->subYears(self::IDENTITY_YEARS)->toDateString())
                ->where('id', '>', $after)->orderBy('id')->limit($limit)->pluck('id');

            if ($page->isEmpty()) {
                break;
            }

            foreach ($page as $id) {
                $after = (int) $id;
                $removed = DB::transaction(function () use ($id): bool {
                    $person = Membership::query()->whereKey($id)->lockForUpdate()->first();

                    if ($person === null || $person->left_on === null || $person->personal_data_removed_at !== null) {
                        return false;
                    }

                    $user = User::query()->whereKey($person->user_id)->lockForUpdate()->firstOrFail();

                    if ($this->hasOtherLiveMembership($person) || $this->blockers($person) !== []) {
                        return false;
                    }

                    $this->deleteAddresses($person, null);
                    $this->identify($person, $user, null);

                    return true;
                });

                if ($removed) {
                    $done['people']++;
                }

                if ($done['people'] >= $limit) {
                    break 2;
                }
            }
        }

        return $done;
    }

    /** Another live place (not deleted and not left) that uses the same sign-in (any contract: one plain read of ids, no other contract's data). */
    private function hasOtherLiveMembership(Membership $person): bool
    {
        return DB::table($person->getTable())->where('user_id', $person->user_id)->whereNull('deleted_at')->where('id', '!=', $person->getKey())->whereNull('left_on')->exists();
    }

    /** Deletes the person's addresses (live and in the recycle bin) for good. Returns how many. */
    private function deleteAddresses(Membership $person, ?Authenticatable $by): int
    {
        $addresses = PersonAddress::withTrashed()->where('membership_id', $person->getKey())->orderBy('id')->lockForUpdate()->get();

        if ($addresses->isEmpty()) {
            return 0;
        }

        PersonAddress::withoutAuditing(function () use ($addresses): void {
            $addresses->each(fn (PersonAddress $address) => $address->forceDelete());
        });

        AuditRow::write($person, 'addresses_deleted', $by, [], ['count' => $addresses->count()], $person->contract_id);

        return $addresses->count();
    }

    private function identify(Membership $person, User $user, ?Authenticatable $by): void
    {
        $oldEmail = (string) $user->getAttribute('email');

        User::withoutAuditing(function () use ($user): void {
            $user->forceFill([
                'name' => '[removed]',
                'email' => 'leaver-'.$user->getKey().'@removed.invalid',
                'password' => bin2hex(random_bytes(32)),
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
                'remember_token' => null,
                'session_version' => $user->session_version + 1,
            ])->save();
        });

        DB::table('password_reset_tokens')->where('email', $oldEmail)->delete();

        $person->forceFill(['personal_data_removed_at' => now()])->save();

        AuditRow::write($user, 'personal_data_removed', $by, [], ['fields' => ['name', 'email', 'password', 'app_authentication_secret', 'app_authentication_recovery_codes']], $person->contract_id);
    }
}
