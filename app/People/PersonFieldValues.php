<?php

namespace App\People;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Components\FieldValues;
use App\ContractEngine\ContractParts;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The values of the fields people added to the Staff details field group (Task CF). The field group is asked for each person, so a
 * value lives on the person's place in the contract (`contract_user.field_values`, audited with the rest of the membership) and is
 * entered on their People record or in the People import. The fields are read from the contract in context only, so another contract's
 * fields are never offered, and a save re-reads the person inside that contract and checks the permission and the contract again.
 */
final class PersonFieldValues
{
    public function __construct(private readonly ContractContext $context) {}

    /**
     * The per-person fields of the contract in context that a value can be entered for today.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(): array
    {
        $fields = [];

        foreach (ContractPart::query()->where('part', ContractPartName::PeopleAccounts->value)->first()?->blocks ?? [] as $block) {
            if ($block['type'] !== BlueprintBlock::TYPE || ($block['data']['component'] ?? null) !== FieldValues::PEOPLE_COMPONENT) {
                continue;
            }

            foreach ($block['data']['fields'] as $field) {
                if (FieldValues::home($field, perPerson: true) === FieldValues::PERSON && FieldValues::enterable($field)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Checks one person's values (strict: a refusal names the field) and returns the clean ones.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function clean(array $input): array
    {
        return FieldValues::clean($this->fields(), $input);
    }

    /**
     * Saves one person's values for the contract in context. Values of fields that have since been removed stay stored, not shown.
     *
     * @param  array<string, mixed>  $input  field key => value
     *
     * @throws AuthorizationException when the staff member may not change this contract or the person is not in it
     */
    public function save(Membership $person, array $input, Staff $by): Membership
    {
        StaffActor::require($by, ContractParts::UPDATE_PERMISSION);

        return $this->set($person, $this->clean($input));
    }

    /**
     * Writes already-checked values (from clean()) on a person of the contract in context. The caller has checked the permission: the
     * People import does it when it adds the person.
     *
     * @param  array<string, mixed>  $clean
     */
    public function set(Membership $person, array $clean): Membership
    {
        if (! $this->context->has() || (int) $person->contract_id !== $this->context->id()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return DB::transaction(function () use ($person, $clean): Membership {
            $fresh = Membership::query()->whereKey($person->getKey())->lockForUpdate()->first() ?? throw new AuthorizationException('You don’t have permission to do that.');
            $keep = array_diff_key((array) $fresh->field_values, array_flip(array_column($this->fields(), 'key')));
            $fresh->fill(['field_values' => $clean + $keep])->save();

            return $fresh;
        });
    }
}
