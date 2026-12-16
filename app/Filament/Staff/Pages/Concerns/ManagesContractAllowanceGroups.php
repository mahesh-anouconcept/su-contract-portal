<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Allowances\AllowanceRules;
use App\Allowances\StaffActor;
use App\ContractEngine\Blocks\ContractProductOptions;
use App\Filament\Outcome;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use Illuminate\Validation\Rule;

/**
 * The allowance groups and entitlements card of the contract editor: live data, written only through AllowanceRules
 * (permission, contract and audit are checked there again). A row is one "who" (department, employment type, job role,
 * site) in one group, with its starter and each-period quantities. The host page uses ManagesContractAccounts.
 */
trait ManagesContractAllowanceGroups
{
    public string $newGroupName = '';

    /** @var list<int|string> */
    public array $newGroupProducts = [];

    public ?int $ruleGroup = null;

    public string $ruleDepartment = '';

    public string $ruleEmployment = '';

    public string $ruleJobRole = '';

    public ?int $ruleSite = null;

    public string $ruleStarter = '';

    public string $ruleReplacement = '';

    /** The inline "Add group" row: a name and the products that count against it. */
    public function addAllowanceGroupInline(): void
    {
        abort_unless(self::permits(StaffActor::SET_UP), 403);
        $this->enterContract();

        $data = $this->validate([
            'newGroupName' => ['required', 'string', 'max:60'],
            'newGroupProducts' => ['array', 'max:200'],
            'newGroupProducts.*' => ['integer', Rule::in(array_keys(app(ContractProductOptions::class)->options()))],
        ], [], ['newGroupName' => 'group name']);

        if (Outcome::run(fn () => app(AllowanceRules::class)->saveGroup(null, $data['newGroupName'], array_map('intval', $data['newGroupProducts'] ?? []), $this->staff()), 'Group added')) {
            $this->reset('newGroupName', 'newGroupProducts');
        }
    }

    /** The inline "Add who" row: starter and each-period quantities for one kind of person in one group. */
    public function addAllowanceRuleInline(): void
    {
        abort_unless(self::permits(StaffActor::SET_UP), 403);
        $this->enterContract();

        $data = $this->validate([
            'ruleGroup' => ['required', 'integer'],
            'ruleDepartment' => ['nullable', 'string', 'max:60'],
            'ruleEmployment' => ['nullable', 'string', 'max:60'],
            'ruleJobRole' => ['nullable', 'string', 'max:60'],
            'ruleSite' => ['nullable', 'integer'],
            'ruleStarter' => ['nullable', 'integer', 'min:0', 'max:999'],
            'ruleReplacement' => ['nullable', 'integer', 'min:0', 'max:999'],
        ], [], ['ruleGroup' => 'allowance group', 'ruleStarter' => 'starter amount', 'ruleReplacement' => 'replacement amount']);

        $group = AllowanceGroup::query()->with('rules')->find($data['ruleGroup']) ?? abort(404);
        abort_if($data['ruleSite'] !== null && Account::query()->whereKey($data['ruleSite'])->doesntExist(), 404);

        if (($data['ruleStarter'] ?? '') === '' && ($data['ruleReplacement'] ?? '') === '') {
            $this->addError('ruleStarter', 'Give a starter amount, a replacement amount, or both.');

            return;
        }

        $who = [
            'department' => $this->blankToNull($data['ruleDepartment'] ?? null),
            'employment_type' => $this->blankToNull($data['ruleEmployment'] ?? null),
            'job_role' => $this->blankToNull($data['ruleJobRole'] ?? null),
            'account_id' => $data['ruleSite'] ?? null,
        ];
        $rules = $this->rulesWithout($group, $this->whoKey($who));

        foreach ([AllowanceRule::STARTER => $data['ruleStarter'] ?? '', AllowanceRule::REPLACEMENT => $data['ruleReplacement'] ?? ''] as $kind => $quantity) {
            if ($quantity !== '' && $quantity !== null) {
                $rules[] = ['kind' => $kind, 'quantity' => (int) $quantity, ...$who];
            }
        }

        if (Outcome::run(fn () => app(AllowanceRules::class)->saveRules($group, $rules, $this->staff()), 'Entitlement saved')) {
            $this->reset('ruleDepartment', 'ruleEmployment', 'ruleJobRole', 'ruleSite', 'ruleStarter', 'ruleReplacement');
        }
    }

    /** Removes one "who" from a group, leaving its other rules as they are. */
    public function removeAllowanceRule(int $groupId, string $whoKey): void
    {
        abort_unless(self::permits(StaffActor::SET_UP), 403);
        $this->enterContract();
        $group = AllowanceGroup::query()->with('rules')->find($groupId) ?? abort(404);

        Outcome::run(fn () => app(AllowanceRules::class)->saveRules($group, $this->rulesWithout($group, $whoKey), $this->staff()), 'Entitlement removed');
    }

    /** @return array<string, mixed> */
    protected function entitlementsView(): array
    {
        $groups = AllowanceGroup::query()->with(['rules.account', 'products'])->orderBy('name')->get();
        $products = app(ContractProductOptions::class)->options();
        $rows = [];

        foreach ($groups as $group) {
            foreach ($group->rules->groupBy(fn (AllowanceRule $rule): string => $this->whoKey($rule->only(AllowanceRule::DIMENSIONS))) as $key => $rules) {
                $first = $rules->first();
                $who = collect([$first->department, $first->employment_type, $first->job_role, $first->account?->name])->filter()->implode(' · ');
                $rows[] = [
                    'group' => $group->id,
                    'key' => $key,
                    'who' => $who === '' ? 'Everyone' : $who,
                    'name' => $group->name,
                    'starter' => $rules->firstWhere('kind', AllowanceRule::STARTER)?->quantity,
                    'replacement' => $rules->firstWhere('kind', AllowanceRule::REPLACEMENT)?->quantity,
                ];
            }

            if ($group->rules->isEmpty()) {
                $rows[] = ['group' => $group->id, 'key' => '', 'who' => 'No rules yet', 'name' => $group->name, 'starter' => null, 'replacement' => null];
            }
        }

        $lists = (array) ($this->data['staff_details'] ?? []);

        return [
            'canSet' => self::permits(StaffActor::SET_UP),
            'rows' => $rows,
            'groups' => $groups->pluck('name', 'id')->all(),
            'products' => $products,
            'sites' => Account::query()->orderBy('name')->pluck('name', 'id')->all(),
            'departments' => array_values(array_filter((array) ($lists['departments'] ?? []), 'is_string')),
            'employment' => array_values(array_filter((array) ($lists['employment_types'] ?? []), 'is_string')),
        ];
    }

    /** @param array<string, mixed> $who */
    private function whoKey(array $who): string
    {
        return implode('|', array_map(fn (string $dimension): string => (string) ($who[$dimension] ?? ''), AllowanceRule::DIMENSIONS));
    }

    /** @return list<array<string, mixed>> the group's rules as saveRules takes them, without one "who". */
    private function rulesWithout(AllowanceGroup $group, string $whoKey): array
    {
        return $group->rules->sortBy('id')->reject(fn (AllowanceRule $rule): bool => $this->whoKey($rule->only(AllowanceRule::DIMENSIONS)) === $whoKey)
            ->map(fn (AllowanceRule $rule): array => $rule->only(['kind', 'quantity', ...AllowanceRule::DIMENSIONS]))->values()->all();
    }

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
