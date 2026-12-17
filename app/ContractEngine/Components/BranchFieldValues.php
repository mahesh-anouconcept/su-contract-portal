<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\StaffActor;
use App\Models\Account;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Details, "Per branch or site": the values of the fields people added to a field group, kept for one branch or site (`accounts.field_values`,
 * audited with the account). The fields are read from the contract in context only, and the branch is read inside that contract, so another
 * contract's fields and branches are never offered or written. A save re-checks the permission and the contract, and the values are checked
 * by FieldValues, the same rules as a value on the contract or on a person.
 */
final class BranchFieldValues
{
    public function __construct(private readonly ContractContext $context) {}

    /**
     * The fields of one field group (its card id) that a value can be entered for, for each branch or site.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(string $cardId): array
    {
        $fields = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                if ($block['type'] !== BlueprintBlock::TYPE || ($block['key'] ?? null) !== $cardId) {
                    continue;
                }

                foreach ($block['data']['fields'] ?? [] as $field) {
                    if (($field['engine'] ?? null) === null && FieldValues::home($field, perPerson: false) === FieldValues::CONTRACT && FieldValues::enterable($field)) {
                        $fields[] = $field;
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * Saves one branch's values for one field group. Values of fields that have since been removed stay stored, not shown.
     *
     * @param  array<string, mixed>  $input  field key => value
     *
     * @throws AuthorizationException when the staff member may not change this contract, or the branch is not in it
     */
    public function save(int $branchId, string $cardId, array $input, Staff $by): Account
    {
        StaffActor::require($by, ContractParts::UPDATE_PERMISSION);

        if (! $this->context->has()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $fields = $this->fields($cardId);
        $clean = FieldValues::clean($fields, $input);

        return DB::transaction(function () use ($branchId, $clean, $fields): Account {
            $branch = Account::query()->whereKey($branchId)->lockForUpdate()->first() ?? throw new AuthorizationException('You don’t have permission to do that.');

            if ((int) $branch->contract_id !== $this->context->id()) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }

            $keep = array_diff_key((array) $branch->field_values, array_flip(array_column($fields, 'key')));
            $branch->forceFill(['field_values' => $clean + $keep])->save();

            return $branch;
        });
    }
}
