<?php

namespace App\Allowances;

use App\Auth\ClientAccess;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Models\AllowanceAccount;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The allowance ledger: every change to anyone's allowance is an add-only entry posted here, in a
 * transaction, while the allowance account rows involved are locked.
 *
 * One lock order for every action (plan revision 1), shared with 12B:
 *   1. (Southern Uniforms actions only) the staff actor, re-read (StaffActor);
 *   2. the order row (OrderLines::lockForLine);
 *   3. every allowance account touched, in ascending id (lockAccounts).
 * The balance is checked and the entries posted under those locks, so two orders can never
 * spend the same unit.
 */
final class Allowances
{
    public function __construct(
        private readonly OrderLines $lines,
        private readonly AllowanceRules $rules,
        private readonly ClientAccess $access,
    ) {}

    /**
     * Starts a person's allowance (their membership was activated): creates an account for each
     * group they don't have yet, and posts its starter grant. Doing it again changes nothing.
     */
    public function start(Membership $person): void
    {
        DB::transaction(function () use ($person): void {
            $locked = Membership::query()->whereKey($person->getKey())->lockForWrite()->firstOrFail();

            if (! $locked->isActive()) {
                return;
            }

            if ($locked->started_on === null) {
                $locked->forceFill(['started_on' => Periods::today()->toDateString()])->save();
            }

            $terms = AllowanceTerms::live();
            [$start, $end] = Periods::window($terms, Periods::anchor($terms, $locked), Periods::today());
            $existing = AllowanceAccount::query()->where('membership_id', $locked->getKey())->pluck('allowance_group_id')->all();

            foreach (AllowanceGroup::query()->whereNotIn('id', $existing)->orderBy('id')->get() as $group) {
                $account = new AllowanceAccount;
                $account->forceFill([
                    'membership_id' => $locked->getKey(),
                    'allowance_group_id' => $group->getKey(),
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                ])->save();

                $quantity = $this->rules->quantityFor($locked, $group->getKey(), AllowanceRule::STARTER);

                if ($quantity > 0) {
                    $this->post($account, AllowanceEntry::GRANT, $quantity, ['source' => AllowanceEntry::SOURCE_START]);
                }
            }
        });
    }

    /**
     * Re-windows the open accounts when the live terms moved between "never resets" and a periodic allowance, so no account is
     * left on the wrong kind of end date. Runs when a version is published and at the start of the daily reset, so a version
     * dated for later is handled the day it starts. Idempotent, one audited save per account, each under its row lock.
     *   - To "never resets": the end becomes the far-future date, so the old end no longer grants a new period.
     *   - From "never resets": the end is the first future period end counted from the person's anchor date.
     * The period start and the entries stay as they are: nothing is granted or expired by the change itself, except that an account whose period
     * had already ended is reset (expired) first, through the normal reset path.
     */
    public function alignPeriodsToTerms(): int
    {
        return DB::transaction(function (): int {
            $terms = AllowanceTerms::live();
            $never = Periods::NEVER;
            $wrong = AllowanceAccount::query()->where('period_end', $terms->neverResets() ? '<>' : '=', $never)->orderBy('id')->pluck('id')->all();
            $changed = 0;

            foreach ($wrong as $id) {
                $account = $this->lockAccounts([$id])[$id];

                // A period that has already ended is reset first (the old balance expires, the new period is granted) by the normal path,
                // so changing the terms never skips an expiry. Only then is the end moved.
                if (! Periods::date($account->period_end)->greaterThan(Periods::today())) {
                    $this->resetAccount($id, Periods::today());
                    $account = $this->lockAccounts([$id])[$id];
                }

                if ($terms->neverResets() ? $account->period_end->toDateString() === $never : $account->period_end->toDateString() !== $never) {
                    continue;
                }

                if ($terms->neverResets()) {
                    $end = Periods::date($never);
                } else {
                    $person = Membership::query()->findOrFail($account->membership_id);
                    [, $end] = Periods::window($terms, Periods::anchor($terms, $person), Periods::today());
                }

                $account->forceFill(['period_end' => $end->toDateString()])->save();
                $changed++;
            }

            return $changed;
        });
    }

    /**
     * Reserves allowance for one order line (checkout, 13A; order edits, 16): one `reserve -1`
     * entry per unit. Refused if the person doesn't have that many available.
     *
     * @return Collection<int, AllowanceEntry>
     */
    public function reserve(Membership $person, int $groupId, int $quantity, int $lineId): Collection
    {
        return $this->reserveLines([['line' => $lineId, 'group' => $groupId, 'quantity' => $quantity, 'membership' => $person->getKey()]]);
    }

    /**
     * Reserves allowance for several lines of one order at once: every account involved is locked
     * up front, in ascending id, so two orders touching the same groups can't deadlock. All or
     * nothing. A line already reserved for the same quantity returns its entries unchanged.
     *
     * A line is reserved against its items group, and also against the contract's money limit when `money` is true. A request whose
     * group is the money group itself reserves money only (a product with no items group). Money is one entry per unit, each for the
     * line's unit price in cents (GST included), so release and return give back unit by unit exactly as items do.
     *
     * @param  list<array{line: int, group: int, quantity: int, membership?: int, money?: bool}>  $requests
     * @return Collection<int, AllowanceEntry>
     */
    public function reserveLines(array $requests): Collection
    {
        return DB::transaction(function () use ($requests): Collection {
            if ($requests === []) {
                throw new AllowanceRefused('Nothing to reserve.');
            }

            $facts = [];

            foreach ($requests as $request) {
                if (isset($facts[$request['line']])) {
                    throw new AllowanceRefused('Each order line can be reserved once per order.');
                }

                $facts[$request['line']] = $this->lockedLine($request['line']);
            }

            if (count(array_unique(array_map(fn (OrderLineFacts $line): int => $line->orderId, $facts))) !== 1) {
                throw new AllowanceRefused('Reserve one order at a time.');
            }

            $moneyGroup = $this->rules->moneyGroup();
            $legs = [];
            $existing = [];

            foreach ($requests as $request) {
                $line = $facts[$request['line']];
                $quantity = $request['quantity'];

                if (isset($request['membership']) && $request['membership'] !== $line->membershipId) {
                    throw new AllowanceRefused('This order line belongs to someone else.');
                }

                if (! $line->employerFunded || $quantity < 1 || $quantity > $line->quantity) {
                    throw new AllowanceRefused('Only the employer-funded units of a line can be reserved.');
                }

                // An allowance line is funded whole (12B splits payers into separate lines), so
                // the per-line counts used by release and return always match the reserves.
                if ($quantity !== $line->quantity) {
                    throw new AllowanceRefused('Reserve every unit of the line: a line is funded by the allowance in full or not at all.');
                }

                $itemsGroup = $this->rules->groupOfProduct($line->productId);
                $moneyOnly = $moneyGroup !== null && $request['group'] === $moneyGroup;

                if ($moneyOnly ? $itemsGroup !== null : $itemsGroup !== $request['group']) {
                    throw new AllowanceRefused('This item doesn’t count against that allowance.');
                }

                if (($request['money'] ?? false) && $moneyGroup === null) {
                    throw new AllowanceRefused('This contract has no money limit.');
                }

                $legs[$line->id] = [];

                if (! $moneyOnly) {
                    $legs[$line->id][] = ['account' => $this->accountFor($line->membershipId, $request['group']), 'per' => 1];
                }

                // A free item takes no money, so it has no money entries to release later.
                if (($moneyOnly || ($request['money'] ?? false)) && $line->unitCents > 0) {
                    $legs[$line->id][] = ['account' => $this->accountFor($line->membershipId, (int) $moneyGroup), 'per' => $line->unitCents];
                }

                $existing[$line->id] = AllowanceEntry::query()->where('order_line_id', $line->id)->where('type', AllowanceEntry::RESERVE)->orderBy('id')->get();
            }

            $accountIds = [];

            foreach ($legs as $lineLegs) {
                foreach ($lineLegs as $leg) {
                    $accountIds[] = $leg['account']->getKey();
                }
            }

            $locked = $this->lockCurrent($accountIds);
            $needed = [];

            foreach ($requests as $request) {
                $line = $request['line'];

                if ($existing[$line]->isNotEmpty()) {
                    // A retry of the same reservation returns it; anything else, including a line
                    // whose units were since released or returned, is refused.
                    $same = $this->reversedIds($line) === [] && $existing[$line]->count() === $request['quantity'] * count($legs[$line]);

                    foreach ($legs[$line] as $leg) {
                        $mine = $existing[$line]->where('allowance_account_id', $leg['account']->getKey());
                        $same = $same && $mine->count() === $request['quantity'] && $mine->every(fn (AllowanceEntry $entry): bool => $entry->quantity === -$leg['per']);
                    }

                    if (! $same) {
                        throw new AllowanceRefused('This order line is already reserved.');
                    }

                    continue;
                }

                foreach ($legs[$line] as $leg) {
                    $id = $leg['account']->getKey();
                    $needed[$id] = ($needed[$id] ?? 0) + $request['quantity'] * $leg['per'];
                }
            }

            foreach ($needed as $id => $amount) {
                $available = $this->available($id);

                if ($available < $amount) {
                    $group = AllowanceGroup::query()->find($locked[$id]->allowance_group_id);

                    throw new AllowanceRefused($group?->isMoney()
                        ? "Not enough of the {$group->name} limit left: {$group->show($available)} available, {$group->show($amount)} needed."
                        : "Not enough {$group?->name} allowance left: {$available} available, {$amount} needed.");
                }
            }

            $posted = new Collection;

            foreach ($requests as $request) {
                $line = $request['line'];

                if ($existing[$line]->isNotEmpty()) {
                    $posted = $posted->merge($existing[$line]);

                    continue;
                }

                foreach ($legs[$line] as $leg) {
                    for ($unit = 0; $unit < $request['quantity']; $unit++) {
                        $posted->push($this->post($locked[$leg['account']->getKey()], AllowanceEntry::RESERVE, -$leg['per'], ['order_line_id' => $line]));
                    }
                }
            }

            return $posted->values();
        });
    }

    /**
     * Gives back reserved units of a line that won't ship (cancelled or rejected): one `release
     * +1` per unit. With $reserveEntryIds, exactly those units; otherwise every unit still
     * releasable. A unit already released (a retry, a double click) is skipped, so calling it
     * again changes nothing. If the unit's period has ended since, an `expire` is posted with it,
     * so the new period never gains units.
     *
     * @param  list<int>|null  $reserveEntryIds
     * @return Collection<int, AllowanceEntry> the release entries posted
     */
    public function release(int $lineId, string $reason, ?array $reserveEntryIds = null): Collection
    {
        return DB::transaction(function () use ($lineId, $reason, $reserveEntryIds): Collection {
            $line = $this->lockedLine($lineId);
            $reserves = AllowanceEntry::query()->where('order_line_id', $line->id)->where('type', AllowanceEntry::RESERVE)->orderBy('id')->get();

            if ($reserveEntryIds !== null && array_diff($reserveEntryIds, $reserves->modelKeys()) !== []) {
                throw new AllowanceRefused('Choose units of this order line.');
            }

            $accounts = $this->lockAccounts($reserves->pluck('allowance_account_id')->unique()->values()->all());
            $reversed = $this->reversedIds($line->id);
            $posted = new Collection;

            // Each account (the items group, and the money limit when the line used both) is released on its own: units that
            // shipped and have not come back stay with the person in each of them.
            foreach ($reserves->groupBy('allowance_account_id') as $accountId => $accountReserves) {
                $open = $accountReserves->reject(fn (AllowanceEntry $entry): bool => in_array($entry->getKey(), $reversed, true))
                    ->when($reserveEntryIds !== null, fn (Collection $open) => $open->whereIn('id', $reserveEntryIds))
                    ->sortByDesc('id')->values();
                // Units still out with the person (shipped, not returned) are among the open reserves
                // and can never be released.
                $returned = AllowanceEntry::query()->where('order_line_id', $line->id)->where('allowance_account_id', $accountId)->where('type', AllowanceEntry::RETURN)->count();
                $openCount = $accountReserves->count() - $accountReserves->filter(fn (AllowanceEntry $entry): bool => in_array($entry->getKey(), $reversed, true))->count();
                $releasable = max(0, $openCount - max(0, $line->shipped - $returned));

                if ($reserveEntryIds !== null && $open->count() > $releasable) {
                    throw new AllowanceRefused("Only {$releasable} of these units can still be released; the rest have shipped.");
                }

                foreach ($open->take($releasable) as $reserve) {
                    $posted->push($this->reverse($accounts[$reserve->allowance_account_id], $reserve, AllowanceEntry::RELEASE, $line->id, $reason));
                }
            }

            return $posted;
        });
    }

    /**
     * A dispatched unit came back (16 calls it; exchanges post nothing): `return +1` gives the
     * unit back to the allowance. Allowed only while the line's returns are fewer than the units
     * shipped. A covered paid unit gives its unit back, not money. Returns null for a line that
     * used no allowance (a paid item gets a normal refund instead).
     */
    public function returnUnit(int $lineId): ?AllowanceEntry
    {
        return DB::transaction(function () use ($lineId): ?AllowanceEntry {
            $line = $this->lockedLine($lineId);
            $units = AllowanceEntry::query()->where('order_line_id', $line->id)
                ->whereIn('type', [AllowanceEntry::RESERVE, AllowanceEntry::COVER])->orderBy('id')->get();

            if ($units->isEmpty()) {
                return null;
            }

            $accounts = $this->lockAccounts($units->pluck('allowance_account_id')->unique()->values()->all());
            $reversed = $this->reversedIds($line->id);
            $plans = [];

            // One unit comes back to each account the line used (the items group and the money limit move together).
            foreach ($units->groupBy('allowance_account_id') as $accountId => $accountUnits) {
                $returned = AllowanceEntry::query()->where('order_line_id', $line->id)->where('allowance_account_id', $accountId)->where('type', AllowanceEntry::RETURN)->count();
                $unit = $accountUnits->first(fn (AllowanceEntry $entry): bool => ! in_array($entry->getKey(), $reversed, true));

                if ($returned >= $line->shipped || $unit === null) {
                    throw new AllowanceRefused('Every shipped unit of this item has already been returned.');
                }

                $plans[] = [$accounts[$accountId], $unit];
            }

            $first = null;

            foreach ($plans as [$account, $unit]) {
                $entry = $this->reverse($account, $unit, AllowanceEntry::RETURN, $line->id, null);
                $first ??= $entry;
            }

            return $first;
        });
    }

    /**
     * Southern Uniforms staff change one person's allowance, with a reason and who asked. A
     * positive adjustment can end on a date: the daily job then expires what is left of it.
     */
    public function adjust(
        Membership $person,
        int $groupId,
        int $quantity,
        string $reason,
        string $requestedBy,
        ?CarbonImmutable $until,
        Staff $by,
        ?AllowanceAdjustmentRequest $request = null,
    ): AllowanceEntry {
        return DB::transaction(function () use ($person, $groupId, $quantity, $reason, $requestedBy, $until, $by, $request): AllowanceEntry {
            $actor = StaffActor::assert($by, StaffActor::ADJUST);
            $reason = trim($reason);
            $requestedBy = trim($requestedBy);

            if ($quantity === 0 || abs($quantity) > 999) {
                throw new AllowanceRefused('Adjust by between 1 and 999 items, up or down.');
            }

            if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
                throw new AllowanceRefused('Give a reason (up to 500 characters).');
            }

            if ($requestedBy === '' || mb_strlen($requestedBy) > 120) {
                throw new AllowanceRefused('Say who asked for this change.');
            }

            if ($until !== null && ($quantity < 0 || ! $until->greaterThan(Periods::today()))) {
                throw new AllowanceRefused('Only an increase can have an end date, and it must be after today.');
            }

            if (AllowanceGroup::query()->whereKey($groupId)->value('unit') === AllowanceGroup::MONEY) {
                throw new AllowanceRefused('A money limit can’t be adjusted by hand yet. Change its rules instead.');
            }

            $target = Membership::query()->whereKey($person->getKey())->firstOrFail();
            $account = $this->accountFor($target->getKey(), $groupId);
            $locked = $this->lockCurrent([$account->getKey()])[$account->getKey()];
            $available = $this->available($locked->getKey());

            if ($available + $quantity < 0) {
                throw new AllowanceRefused("They have only {$available} available, so it can go down by at most {$available}.");
            }

            return $this->post($locked, AllowanceEntry::ADJUST, $quantity, [
                'reason' => $reason,
                'requested_by' => $requestedBy,
                'effective_until' => $until?->toDateString(),
                'adjustment_request_id' => $request?->getKey(),
            ], $actor);
        });
    }

    /**
     * "Cover this item": the person paid for a line by card, then got more allowance. Staff cover
     * some of its units from the allowance they have now: one `cover -1` per unit, the units move
     * from the person to the employer, and a refund request is written (OrderLines::coverUnits),
     * all in one transaction. Needs the client's approval recorded (an approved adjustment request
     * for this line, or a note naming who approved it), and must be within the cover window.
     *
     * @return Collection<int, AllowanceEntry>
     */
    public function cover(int $lineId, int $units, string $approval, Staff $by, ?AllowanceAdjustmentRequest $request = null): Collection
    {
        return DB::transaction(function () use ($lineId, $units, $approval, $by, $request): Collection {
            $actor = StaffActor::assert($by, StaffActor::ADJUST);
            $line = $this->lockedLine($lineId);
            $approval = trim($approval);

            if ($line->employerFunded || ! $line->paidByCard) {
                throw new AllowanceRefused('Only items the person paid for by card can be covered.');
            }

            // The order's own rules apply: its pinned version, not today's.
            $version = $this->pinnedVersion($line->orderId);

            if ($version !== null && OrderRules::personPaysEverything($version)) {
                throw new AllowanceRefused('This contract has each person pay for everything by card, so no allowance can be used to cover an item.');
            }

            $coverDays = $this->coverDays($version);

            if ($line->deliveredOn !== null && Periods::today()->greaterThan(Periods::date($line->deliveredOn)->addDays($coverDays))) {
                throw new AllowanceRefused("This item was delivered more than {$coverDays} days ago, so it can’t be covered. The extra allowance still counts for future orders.");
            }

            if ($request !== null) {
                // Locked (after the order row, before the accounts), so one approval funds at
                // most the units it approved, however often it is used.
                $approved = AllowanceAdjustmentRequest::query()->whereKey($request->getKey())->where('status', AllowanceAdjustmentRequest::APPROVED)
                    ->where('membership_id', $line->membershipId)->where('order_line_id', $line->id)->lockForWrite()->first();

                if ($approved === null) {
                    throw new AllowanceRefused('That request isn’t an approved request to cover this item.');
                }

                $usedUnderRequest = AllowanceEntry::query()->where('type', AllowanceEntry::COVER)->where('adjustment_request_id', $approved->getKey())->distinct()->count('unit_no');

                if ($usedUnderRequest + $units > $approved->quantity) {
                    throw new AllowanceRefused("The client approved {$approved->quantity} unit(s) with that request, and {$usedUnderRequest} already covered. Record a new approval to cover more.");
                }
            } elseif (mb_strlen($approval) < 3 || mb_strlen($approval) > 500) {
                throw new AllowanceRefused('Record who at the client approved covering this item.');
            }

            // The items group the product counts against, and the contract's money limit (which covers every product), if any.
            $itemsGroup = $this->rules->groupOfProduct($line->productId);
            $moneyGroup = $this->rules->moneyGroup();

            if ($itemsGroup === null && $moneyGroup === null) {
                throw new AllowanceRefused('This item doesn’t count against an allowance.');
            }

            $legs = [];

            if ($itemsGroup !== null) {
                $legs[] = ['account' => $this->accountFor($line->membershipId, $itemsGroup), 'per' => 1, 'money' => false];
            }

            // A free item takes no money, exactly as when it was reserved.
            if ($moneyGroup !== null && $line->unitCents > 0) {
                $legs[] = ['account' => $this->accountFor($line->membershipId, $moneyGroup), 'per' => $line->unitCents, 'money' => true];
            }

            if ($legs === []) {
                throw new AllowanceRefused('This item doesn’t count against an allowance.');
            }

            $locked = $this->lockCurrent(array_map(fn (array $leg): int => $leg['account']->getKey(), $legs));
            // Units already covered are counted across every account of the line, as distinct unit numbers: the contract's rules may
            // have changed between two covers, so the first leg is not always the account the earlier units were taken from.
            $covered = AllowanceEntry::query()->where('order_line_id', $line->id)->where('type', AllowanceEntry::COVER)->distinct()->count('unit_no');
            $coverable = $line->quantity - $line->returned - $covered;

            if ($coverable <= 0) {
                throw new AllowanceRefused('Every unit of this item is already covered or returned. Nothing was changed.');
            }

            if ($units < 1 || $units > $coverable) {
                throw new AllowanceRefused("Choose between 1 and {$coverable} units to cover.");
            }

            foreach ($legs as $leg) {
                $available = $this->available($leg['account']->getKey());
                $needed = $units * $leg['per'];

                if ($available < $needed) {
                    throw new AllowanceRefused($leg['money']
                        ? "Not enough of their spending limit left: \${$this->dollars($available)} available now, \${$this->dollars($needed)} needed to cover {$units} unit(s). Nothing was changed."
                        : "They have {$available} available now, so {$units} can’t be covered. Allowance for a future period can’t be used yet.");
                }
            }

            $posted = new Collection;
            $coverIds = [];

            for ($unit = 1; $unit <= $units; $unit++) {
                foreach ($legs as $index => $leg) {
                    $entry = $this->post($locked[$leg['account']->getKey()], AllowanceEntry::COVER, -$leg['per'], [
                        'order_line_id' => $line->id,
                        'unit_no' => $covered + $unit,
                        'reason' => $request === null ? $approval : "Approved request #{$request->getKey()}",
                        'adjustment_request_id' => $request?->getKey(),
                    ], $actor);
                    $posted->push($entry);

                    if ($index === 0) {
                        $coverIds[] = $entry->getKey();
                    }
                }
            }

            $this->lines->coverUnits($line, $coverIds);

            return $posted;
        });
    }

    /**
     * Locks the accounts, then rolls any whose period has ended to the current period, under the
     * lock, so no spend or adjustment ever lands in (or draws on) an overdue period while the
     * daily reset hasn't run yet. A reset is idempotent.
     *
     * @param  list<int>  $ids
     * @return Collection<int, AllowanceAccount> keyed by id
     */
    private function lockCurrent(array $ids): Collection
    {
        $locked = $this->lockAccounts($ids);
        $today = Periods::today();
        $overdue = $locked->filter(fn (AllowanceAccount $account): bool => ! Periods::date($account->period_end)->greaterThan($today));

        if ($overdue->isEmpty()) {
            return $locked;
        }

        foreach ($overdue as $id => $account) {
            $this->resetAccount($id, $today);
        }

        return $this->lockAccounts($ids);
    }

    /**
     * Locks allowance account rows in ascending id (lock order step 3), inside the caller's
     * transaction. Refused if any is not in the current contract.
     *
     * @param  list<int>  $ids
     * @return Collection<int, AllowanceAccount> keyed by id
     */
    public function lockAccounts(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $locked = AllowanceAccount::query()->whereKey($ids)->orderBy('id')->lockForWrite()->get()->keyBy('id');

        if ($locked->count() !== count($ids)) {
            throw (new ModelNotFoundException)->setModel(AllowanceAccount::class, $ids);
        }

        return $locked;
    }

    /**
     * Available, reserved and used for each account, from two queries in all (entries, and the
     * shipped counts of their order lines).
     *
     * @param  list<int>  $accountIds
     * @return array<int, Balance> keyed by account id
     */
    public function balances(array $accountIds): array
    {
        $rows = AllowanceEntry::query()->whereIn('allowance_account_id', $accountIds)
            ->toBase()->get(['allowance_account_id', 'type', 'order_line_id', 'quantity']);
        $shipped = $this->lines->shipped($rows->pluck('order_line_id')->filter()->unique()->map(fn (mixed $id): int => (int) $id)->values()->all());
        $balances = [];

        foreach ($accountIds as $id) {
            $entries = $rows->where('allowance_account_id', $id);
            $reserved = 0;
            $used = 0;

            foreach ($entries->whereNotNull('order_line_id')->groupBy('order_line_id') as $lineId => $lineEntries) {
                $count = fn (string $type): int => $lineEntries->where('type', $type)->count();
                // One unit is 1 in an items account and its price in cents in a money account.
                $per = abs((int) ($lineEntries->first(fn (object $entry): bool => in_array($entry->type, [AllowanceEntry::RESERVE, AllowanceEntry::COVER], true))->quantity ?? 1)) ?: 1;
                $open = $count(AllowanceEntry::RESERVE) - $count(AllowanceEntry::RELEASE);
                $dispatched = $count(AllowanceEntry::RESERVE) > 0 ? min($shipped[(int) $lineId] ?? 0, $open) : $count(AllowanceEntry::COVER);
                $reserved += max(0, $open - $dispatched) * $per;
                $used += ($dispatched - $count(AllowanceEntry::RETURN)) * $per;
            }

            $balances[$id] = new Balance((int) $entries->sum('quantity'), $reserved, $used);
        }

        return $balances;
    }

    /** The units an account can use now: the sum of its entries. */
    public function available(int $accountId): int
    {
        return (int) AllowanceEntry::query()->where('allowance_account_id', $accountId)->sum('quantity');
    }

    /**
     * The daily reset (ResetAllowances job), for up to $limit accounts. Returns true if more may
     * remain, so the job runs again. Idempotent: the unique (account, period, type) index makes a
     * second grant or expiry for one period impossible, and a re-run finds nothing due.
     *   1. People with no account in a group yet (added since they started) get one.
     *   2. Each account whose period has ended: under its row lock, the remaining balance expires
     *      (never a negative one), the period moves on, and the current rules grant the new
     *      period's units. Missed periods are caught up one by one.
     *   3. Ended adjustments expire what is left of them (after the resets).
     */
    public function runResets(int $limit = 500): bool
    {
        $this->alignPeriodsToTerms();

        $groups = AllowanceGroup::query()->count();
        $toStart = Membership::query()->whereNull('deactivated_at')->whereHas('user', fn ($user) => $user->whereNotNull('activated_at'))
            ->has('allowanceAccounts', '<', $groups)->orderBy('id')->limit($limit)->get();

        foreach ($toStart as $person) {
            $this->start($person);
        }

        $today = Periods::today();
        $due = AllowanceAccount::query()->where('period_end', '<=', $today->toDateString())->orderBy('id')->limit($limit)->pluck('id');

        foreach ($due as $id) {
            DB::transaction(fn () => $this->resetAccount((int) $id, $today));
        }

        $ended = AllowanceEntry::query()->where('type', AllowanceEntry::ADJUST)->whereNotNull('effective_until')
            ->where('effective_until', '<', $today->toDateString())
            ->whereDoesntHave('expiry')
            ->whereHas('account', fn ($account) => $account->whereColumn('allowance_accounts.period_start', 'allowance_entries.period_start'))
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ended as $id) {
            DB::transaction(fn () => $this->endAdjustment((int) $id));
        }

        return max($toStart->count(), $due->count(), $ended->count()) >= $limit;
    }

    private function resetAccount(int $accountId, CarbonImmutable $today): void
    {
        $account = $this->lockAccounts([$accountId])[$accountId];
        $person = Membership::query()->findOrFail($account->membership_id);
        $terms = AllowanceTerms::live();

        while (! Periods::date($account->period_end)->greaterThan($today)) {
            $available = $this->available($account->getKey());

            if ($available > 0) {
                $this->post($account, AllowanceEntry::EXPIRE, -$available, ['source' => AllowanceEntry::SOURCE_RESET]);
            }

            $start = Periods::date($account->period_end);
            [, $end] = Periods::window($terms, Periods::anchor($terms, $person), $start);
            $account->forceFill(['period_start' => $start->toDateString(), 'period_end' => $end->toDateString()])->save();
            $account->refresh(); // the stored date strings, so the next step's stale check compares like with like
            $quantity = $person->isActive() ? $this->rules->quantityFor($person, $account->allowance_group_id, AllowanceRule::REPLACEMENT) : 0;

            if ($quantity > 0) {
                $this->post($account, AllowanceEntry::GRANT, $quantity, ['source' => AllowanceEntry::SOURCE_RESET]);
            }
        }
    }

    /**
     * An adjustment's end date has passed, with no reset since it was posted (a reset already
     * expired it): expire what is left of it, taking units from the adjustment first.
     */
    private function endAdjustment(int $adjustId): void
    {
        $adjust = AllowanceEntry::query()->findOrFail($adjustId);
        $account = $this->lockAccounts([$adjust->allowance_account_id])[$adjust->allowance_account_id];

        if (! $adjust->period_start->equalTo($account->period_start) || $adjust->expiry()->exists()) {
            return;
        }

        $unused = max(0, min($adjust->quantity, $this->available($account->getKey())));

        if ($unused > 0) {
            $this->post($account, AllowanceEntry::EXPIRE, -$unused, ['source' => AllowanceEntry::SOURCE_ADJUST_END, 'reverses_entry_id' => $adjust->getKey()]);
        }
    }

    /**
     * Posts one entry on a locked account. The actor is the staff member, or else the signed-in
     * client person, or nobody (the system).
     *
     * @param  array<string, mixed>  $extra
     */
    private function post(AllowanceAccount $account, string $type, int $quantity, array $extra = [], ?Staff $staff = null): AllowanceEntry
    {
        $entry = new AllowanceEntry;
        $entry->forceFill([
            'allowance_account_id' => $account->getKey(),
            'type' => $type,
            'quantity' => $quantity,
            'period_start' => $account->period_start->toDateString(),
            'effective_on' => Periods::today()->toDateString(),
            'actor_staff_id' => $staff?->getKey(),
            'actor_membership_id' => $staff === null ? $this->access->current()?->getKey() : null,
            ...$extra,
        ])->save();

        return $entry;
    }

    /** Posts a release or return of one unit (what it took, back: one item, or its price), and its expiry if the unit's period has ended. */
    private function reverse(AllowanceAccount $account, AllowanceEntry $unit, string $type, int $lineId, ?string $reason): AllowanceEntry
    {
        $reversal = $this->post($account, $type, -$unit->quantity, ['reverses_entry_id' => $unit->getKey(), 'order_line_id' => $lineId, 'reason' => $reason]);

        if ($unit->period_start->lessThan($account->period_start)) {
            $this->post($account, AllowanceEntry::EXPIRE, -$reversal->quantity, ['source' => AllowanceEntry::SOURCE_RELEASE_AFTER_RESET, 'reverses_entry_id' => $reversal->getKey()]);
        }

        return $reversal;
    }

    /** @return list<int> ids of this line's units already released or returned */
    private function reversedIds(int $lineId): array
    {
        return AllowanceEntry::query()->where('order_line_id', $lineId)->whereIn('type', [AllowanceEntry::RELEASE, AllowanceEntry::RETURN])
            ->pluck('reverses_entry_id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The version the order is pinned to. A line with no saved order terms (only possible in tests with
     * stubbed orders) falls back to the live version.
     */
    private function pinnedVersion(int $orderId): ?ContractVersion
    {
        $detail = OrderDetail::query()->where('order_id', $orderId)->first();

        return $detail !== null ? $detail->version : app(ContractVersions::class)->live();
    }

    private function dollars(int $cents): string
    {
        return number_format($cents / 100, 2);
    }

    /** The cover window in days, from that version (the default when there is none). */
    private function coverDays(?ContractVersion $version): int
    {
        return $version === null ? ContractSnapshot::WINDOWS['cover_days'][0] : TimeWindows::of($version)->all()['cover_days'];
    }

    private function lockedLine(int $lineId): OrderLineFacts
    {
        return $this->lines->lockForLine($lineId) ?? throw new ModelNotFoundException("Order line [{$lineId}] not found in this contract.");
    }

    private function accountFor(int $membershipId, int $groupId): AllowanceAccount
    {
        return AllowanceAccount::query()->where('membership_id', $membershipId)->where('allowance_group_id', $groupId)->first()
            ?? throw new AllowanceRefused('This person has no allowance in that group yet.');
    }
}
