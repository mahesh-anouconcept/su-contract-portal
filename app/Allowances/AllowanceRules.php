<?php

namespace App\Allowances;

use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\AllowanceGroupProduct;
use App\Models\AllowanceRule;
use App\Models\AllowanceSettings;
use App\Models\Membership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * A contract's allowance set-up: settings, groups and the products that count against them, and
 * the rules that say who gets how many. Southern Uniforms staff with `Update:Contract` change it.
 * The same class resolves which rule applies to a person, so every screen and the ledger agree.
 *
 * Rule priority (plan): the most specific matching rule (most dimensions set), then the contract
 * default (a rule with no dimensions). Individual adjustments are ledger entries on top. Two rules
 * of the same kind and specificity that could both match one person are ambiguous: saving
 * (publishing) a rule set that contains such a pair is refused.
 */
final class AllowanceRules
{
    /** @var array<string, string> */
    private const DIMENSION_LABELS = [
        'department' => 'department',
        'employment_type' => 'employment type',
        'job_role' => 'job role',
        'account_id' => 'site',
    ];

    public function saveSettings(string $basis, ?string $anchorDate, int $periodMonths, int $coverWindowDays, Staff $by): AllowanceSettings
    {
        return DB::transaction(function () use ($basis, $anchorDate, $periodMonths, $coverWindowDays, $by): AllowanceSettings {
            StaffActor::assert($by, StaffActor::SET_UP);

            if (! in_array($basis, [AllowanceSettings::ANNIVERSARY, AllowanceSettings::FIXED_DATE], true)) {
                throw new AllowanceRefused('Choose when allowances reset.');
            }

            if ($basis === AllowanceSettings::FIXED_DATE && ! $this->isDate($anchorDate)) {
                throw new AllowanceRefused('Choose the date periods start from.');
            }

            if (! in_array($periodMonths, AllowanceSettings::PERIODS, true)) {
                throw new AllowanceRefused('A period lasts 6, 12, 18, 24 or 36 months.');
            }

            if ($coverWindowDays < 0 || $coverWindowDays > 365) {
                throw new AllowanceRefused('The cover window is between 0 and 365 days.');
            }

            $settings = AllowanceSettings::query()->lockForUpdate()->first() ?? new AllowanceSettings;
            $settings->forceFill([
                'reset_basis' => $basis,
                'anchor_date' => $basis === AllowanceSettings::FIXED_DATE ? $anchorDate : null,
                'period_months' => $periodMonths,
                'cover_window_days' => $coverWindowDays,
            ])->save();

            return $settings;
        });
    }

    /**
     * Creates or renames a group and sets the contract products that count against it.
     *
     * @param  list<int>  $productIds
     */
    public function saveGroup(?AllowanceGroup $group, string $name, array $productIds, Staff $by): AllowanceGroup
    {
        return DB::transaction(function () use ($group, $name, $productIds, $by): AllowanceGroup {
            StaffActor::assert($by, StaffActor::SET_UP);
            $name = trim($name);
            $productIds = array_values(array_unique(array_map('intval', $productIds)));

            if ($name === '' || mb_strlen($name) > 60) {
                throw new AllowanceRefused('Give the group a name of up to 60 characters.');
            }

            $locked = $group === null ? new AllowanceGroup : AllowanceGroup::query()->whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            $taken = AllowanceGroup::query()->when($locked->exists, fn ($query) => $query->whereKeyNot($locked->getKey()))->pluck('name');

            if ($taken->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name))) {
                throw new AllowanceRefused('Another group already has this name.');
            }

            if (ContractProduct::query()->whereIn('product_id', $productIds)->count() !== count($productIds)) {
                throw new AllowanceRefused('Choose products this contract sells.');
            }

            if (AllowanceGroupProduct::query()->whereIn('product_id', $productIds)->where('allowance_group_id', '!=', $locked->getKey() ?? 0)->exists()) {
                throw new AllowanceRefused('A product can count against one group only. Remove it from its other group first.');
            }

            $locked->forceFill(['name' => $name])->save();

            foreach (AllowanceGroupProduct::query()->where('allowance_group_id', $locked->getKey())->get() as $link) {
                if (! in_array($link->product_id, $productIds, true)) {
                    $link->delete();
                }
            }

            $linked = AllowanceGroupProduct::query()->where('allowance_group_id', $locked->getKey())->pluck('product_id')->all();

            foreach (array_diff($productIds, $linked) as $productId) {
                $link = new AllowanceGroupProduct;
                $link->forceFill(['allowance_group_id' => $locked->getKey(), 'product_id' => $productId])->save();
            }

            return $locked;
        });
    }

    /** Deletes a group nobody has an allowance in yet, with its products and rules. */
    public function deleteGroup(AllowanceGroup $group, Staff $by): void
    {
        DB::transaction(function () use ($group, $by): void {
            StaffActor::assert($by, StaffActor::SET_UP);
            $locked = AllowanceGroup::query()->whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (AllowanceAccount::query()->where('allowance_group_id', $locked->getKey())->exists()) {
                throw new AllowanceRefused('People already have an allowance in this group, so it can’t be deleted. Set its rules to 0 instead.');
            }

            $locked->products()->get()->each(fn (AllowanceGroupProduct $link) => $link->delete());
            $locked->rules()->get()->each(fn (AllowanceRule $rule) => $rule->delete());
            $locked->delete();
        });
    }

    /**
     * Publishes a group's rules: replaces them all with $rules, refused if any two could tie.
     *
     * @param  list<array<string, mixed>>  $rules  each: kind, quantity, and optional department, employment_type, job_role, account_id
     */
    public function saveRules(AllowanceGroup $group, array $rules, Staff $by): void
    {
        DB::transaction(function () use ($group, $rules, $by): void {
            StaffActor::assert($by, StaffActor::SET_UP);
            $locked = AllowanceGroup::query()->whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            $new = array_map(fn (array $rule): AllowanceRule => $this->ruleFrom($locked, $rule), $rules);
            $ambiguous = $this->ambiguities($new);

            if ($ambiguous !== []) {
                throw new AllowanceRefused('These rules could both apply to the same person: '.$ambiguous[0].' Make one of them more specific.');
            }

            $locked->rules()->get()->each(fn (AllowanceRule $rule) => $rule->delete());

            foreach ($new as $rule) {
                $rule->save();
            }
        });
    }

    /**
     * Pairs of rules of the same kind and specificity that one person could match, described in
     * plain language. Empty when the set can be published.
     *
     * @param  iterable<AllowanceRule>  $rules
     * @return list<string>
     */
    public function ambiguities(iterable $rules): array
    {
        $rules = array_values(is_array($rules) ? $rules : iterator_to_array($rules));
        $found = [];

        foreach ($rules as $i => $rule) {
            foreach (array_slice($rules, $i + 1) as $other) {
                if ($rule->allowance_group_id === $other->allowance_group_id && $rule->kind === $other->kind
                    && $rule->specificity() === $other->specificity() && $rule->overlaps($other)) {
                    $found[] = $this->describe($rule).' and '.$this->describe($other).'.';
                }
            }
        }

        return $found;
    }

    /** Refuses publishing a contract whose rules are ambiguous (task 8's publish calls it). */
    public function assertPublishable(): void
    {
        foreach (AllowanceRule::query()->orderBy('id')->get()->groupBy('allowance_group_id') as $rules) {
            $ambiguous = $this->ambiguities($rules->all());

            if ($ambiguous !== []) {
                throw new AllowanceRefused('These rules could both apply to the same person: '.$ambiguous[0]);
            }
        }
    }

    /**
     * How many units of a group a person gets for one period. Starter grants use the best starter
     * rule, or the best replacement rule when no starter rule matches. No matching rule gives 0.
     */
    public function quantityFor(Membership $person, int $groupId, string $kind): int
    {
        $rules = AllowanceRule::query()->where('allowance_group_id', $groupId)->orderBy('id')->get();
        $best = $this->best($rules->where('kind', $kind), $person);

        if ($best === null && $kind === AllowanceRule::STARTER) {
            $best = $this->best($rules->where('kind', AllowanceRule::REPLACEMENT), $person);
        }

        return $best === null ? 0 : $best->quantity;
    }

    /** The group a product counts against, or null. */
    public function groupOfProduct(int $productId): ?int
    {
        $group = AllowanceGroupProduct::query()->where('product_id', $productId)->value('allowance_group_id');

        return $group === null ? null : (int) $group;
    }

    /** @param  Collection<int, AllowanceRule>  $rules */
    private function best(Collection $rules, Membership $person): ?AllowanceRule
    {
        return $rules->filter(fn (AllowanceRule $rule): bool => $rule->matches($person))
            ->sortBy([fn (AllowanceRule $a, AllowanceRule $b): int => $b->specificity() <=> $a->specificity(), ['id', 'asc']])
            ->first();
    }

    /** @param  array<string, mixed>  $data */
    private function ruleFrom(AllowanceGroup $group, array $data): AllowanceRule
    {
        $kind = $data['kind'] ?? null;
        $quantity = $data['quantity'] ?? null;

        if (! in_array($kind, [AllowanceRule::STARTER, AllowanceRule::REPLACEMENT], true)) {
            throw new AllowanceRefused('Each rule is a starter or a replacement rule.');
        }

        if (! is_numeric($quantity) || (int) $quantity != $quantity || (int) $quantity < 0 || (int) $quantity > 999) {
            throw new AllowanceRefused('Each rule gives between 0 and 999 items.');
        }

        $values = [];

        foreach (['department', 'employment_type', 'job_role'] as $dimension) {
            $value = trim((string) ($data[$dimension] ?? ''));

            if (mb_strlen($value) > 60) {
                throw new AllowanceRefused('Keep each rule value to 60 characters.');
            }

            $values[$dimension] = $value === '' ? null : $value;
        }

        $account = $data['account_id'] ?? null;

        if (filled($account) && ! Account::query()->whereKey((int) $account)->exists()) {
            throw new AllowanceRefused('Choose one of this contract’s sites.');
        }

        $rule = new AllowanceRule;
        $rule->forceFill([
            'allowance_group_id' => $group->getKey(),
            'kind' => $kind,
            'quantity' => (int) $quantity,
            'account_id' => filled($account) ? (int) $account : null,
            ...$values,
        ]);

        return $rule;
    }

    private function describe(AllowanceRule $rule): string
    {
        $parts = [];

        foreach (self::DIMENSION_LABELS as $dimension => $label) {
            $value = $rule->getAttribute($dimension);

            if ($value !== null) {
                $parts[] = $label.' '.($dimension === 'account_id' ? (Account::query()->find($value)->name ?? $value) : $value);
            }
        }

        return "the {$rule->kind} rule for ".($parts === [] ? 'everyone' : implode(', ', $parts));
    }

    private function isDate(?string $value): bool
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->format('Y-m-d') === $value;
        } catch (Throwable) {
            return false;
        }
    }
}
