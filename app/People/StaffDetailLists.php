<?php

namespace App\People;

use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\ContractParts;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * A person's department, job title and employment type, chosen from the contract's Staff details lists (the `staff_details` block, as
 * saved on Details). Allowance rules match on these values, so a value that is not on the list is refused, naming the list. A list the
 * contract leaves empty is not used: the detail is not asked, and a value for it is refused. A person keeps a value that has since left
 * the list until someone changes it. The values live on the person's place in the contract (`contract_user`), audited with the rest of
 * the membership. Only the contract in context is read, so another contract's lists are never offered.
 */
final class StaffDetailLists
{
    /** Person column => the Staff details list it is chosen from, its name, and its column in the People import. */
    public const DETAILS = [
        'department' => ['list' => 'departments', 'label' => 'Department', 'column' => 'department', 'engine' => 'department'],
        'job_role' => ['list' => 'job_titles', 'label' => 'Job title', 'column' => 'job title', 'engine' => 'job_title'],
        'employment_type' => ['list' => 'employment_types', 'label' => 'Employment type', 'column' => 'employment type', 'engine' => 'employment_type'],
    ];

    public function __construct(private readonly ContractContext $context) {}

    /**
     * What the contract made of this built-in detail on Structure (BuiltInFields): its name now, whether it is hidden, its help tip.
     *
     * @return array{label: string, hidden: bool, tip: string|null}
     */
    public function setting(string $column): array
    {
        $set = BuiltInFields::forContract()['staff_details.'.self::DETAILS[$column]['engine']] ?? null;

        return ['label' => $set['label'] ?? self::DETAILS[$column]['label'], 'hidden' => $set['hidden'] ?? false, 'tip' => $set['tip'] ?? null];
    }

    /** The name of a detail on this contract: the one Structure gives it. */
    public function label(string $column): string
    {
        return $this->setting($column)['label'];
    }

    /**
     * The names a column of the People import may have for each detail that is not hidden, in lower case: the original name and the
     * contract's own name for it.
     *
     * @return array<string, list<string>> person column => names
     */
    public function importNames(): array
    {
        $names = [];

        foreach (self::DETAILS as $column => $detail) {
            $setting = $this->setting($column);
            $setting['hidden'] || $names[$column] = array_values(array_unique([$detail['column'], mb_strtolower(trim($setting['label']))]));
        }

        return $names;
    }

    /**
     * The lists this contract uses, by person column. A list with nothing on it is left out.
     *
     * @return array<string, list<string>>
     */
    public function lists(): array
    {
        $data = [];

        foreach (ContractPart::query()->where('part', ContractPartName::PeopleAccounts->value)->first()->blocks ?? [] as $block) {
            if ($block['type'] === 'staff_details') {
                $data = $block['data'];
            }
        }

        $lists = [];

        foreach (self::DETAILS as $column => $detail) {
            if ($this->setting($column)['hidden']) {
                continue;
            }

            $values = array_values(array_filter((array) ($data[$detail['list']] ?? []), fn (mixed $value): bool => is_string($value) && $value !== ''));
            $values === [] || $lists[$column] = $values;
        }

        return $lists;
    }

    /**
     * Checks the values given (person column => text) and returns them as written on the list. A column left out is not changed; an empty
     * value clears it. Matching ignores upper and lower case. `$person`'s current value is accepted even if it has left the list.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     *
     * @throws ValidationException naming the detail and its list
     */
    public function clean(array $input, ?Membership $person = null): array
    {
        $lists = $this->lists();
        $clean = [];
        $errors = [];

        foreach (self::DETAILS as $column => $detail) {
            if (! array_key_exists($column, $input)) {
                continue;
            }

            $given = is_scalar($input[$column]) ? trim((string) $input[$column]) : '';

            if ($given === '') {
                $clean[$column] = null;

                continue;
            }

            $current = $person?->getAttribute($column);
            $match = collect([...($lists[$column] ?? []), ...(is_string($current) ? [$current] : [])])
                ->first(fn (string $value): bool => mb_strtolower($value) === mb_strtolower($given));

            if ($match !== null) {
                $clean[$column] = $match;
            } elseif ($this->setting($column)['hidden']) {
                $errors[$column] = "This contract doesn’t use {$this->label($column)}. Leave it empty.";
            } elseif (! isset($lists[$column])) {
                $errors[$column] = "This contract doesn’t use {$this->label($column)}: its list on Staff details is empty. Leave it empty, or add the list first.";
            } else {
                $errors[$column] = "“{$given}” isn’t on this contract’s {$this->label($column)} list. Choose one of: ".implode(', ', $lists[$column]).'.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * Saves one person's details for the contract in context.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException when the staff member may not change this contract or the person is not in it
     * @throws ValidationException
     */
    public function save(Membership $person, array $input, Staff $by): Membership
    {
        StaffActor::require($by, ContractParts::UPDATE_PERMISSION);

        return $this->set($person, $this->clean($input, $person));
    }

    /**
     * Writes already-checked values (from clean()) on a person of the contract in context. The caller has checked the permission: the
     * People import does it when it adds the person.
     *
     * @param  array<string, string|null>  $clean
     */
    public function set(Membership $person, array $clean): Membership
    {
        if (! $this->context->has() || (int) $person->contract_id !== $this->context->id()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return DB::transaction(function () use ($person, $clean): Membership {
            $fresh = Membership::query()->whereKey($person->getKey())->lockForWrite()->first() ?? throw new AuthorizationException('You don’t have permission to do that.');
            $fresh->forceFill(array_intersect_key($clean, self::DETAILS))->save();

            return $fresh;
        });
    }
}
