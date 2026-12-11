<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\TagsInput;

/** The lists people pick from when their details are filled in. Allowance rules (12A) match on them. */
final class StaffDetailsBlock extends Block
{
    public const LISTS = ['departments' => 'Departments', 'job_titles' => 'Job titles', 'employment_types' => 'Employment types'];

    public function type(): string
    {
        return 'staff_details';
    }

    public function label(): string
    {
        return 'Staff details to collect';
    }

    public function description(): string
    {
        return 'The department, job title and employment type each person has. Allowances and approvals can differ by these, so the lists belong to this contract. Not active yet: people don’t pick from these lists yet. Allowance rules still match on the values they hold.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::PeopleAccounts;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [];

        foreach (array_keys(self::LISTS) as $list) {
            $rules[$list] = ['present', 'array', 'max:'.ChoiceLimits::MAX_CHOICES];
            $rules["{$list}.*"] = ['required', 'string', 'max:'.self::MAX_TEXT, 'distinct:ignore_case'];
        }

        return $rules;
    }

    public function isComplete(array $data): bool
    {
        return array_filter(array_intersect_key($data, self::LISTS)) !== [];
    }

    public function fields(): array
    {
        $help = ['departments' => 'For example Kitchen, Front of house.', 'job_titles' => 'For example Chef, Supervisor.', 'employment_types' => 'For example Full time, Casual.'];

        return array_map(
            fn (string $list): TagsInput => TagsInput::make($list)->label(self::LISTS[$list])->helperText($help[$list].' Type one and press Enter.')->default([]),
            array_keys(self::LISTS),
        );
    }
}
