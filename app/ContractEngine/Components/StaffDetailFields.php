<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Adds per-person text fields to the Staff details field group of the contract in context, the way Structure's "+ Add a field" does
 * (CanvasEdits::saveField on a copy of the stored parts), saved in one ContractParts::saveMany: the contract lock, the stale tokens,
 * every rule and the audit rows of a normal edit apply. The People import uses it for a column the person chose to add (plan 1d).
 * It is a draft change, like any Structure edit; per-person values are read from the draft, so they can be entered straight away.
 */
final class StaffDetailFields
{
    public function __construct(private readonly ContractParts $parts, private readonly CanvasLayout $layout, private readonly ContractBoards $boards, private readonly ComponentLibrary $library) {}

    /**
     * @param  list<string>  $labels  the new fields' names
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function addText(array $labels, Staff $by): void
    {
        if ($labels === []) {
            return;
        }

        StaffActor::require($by, ContractParts::UPDATE_PERMISSION);

        $part = ContractPartName::PeopleAccounts->value;
        // The token is read before the parts, so a change made by someone else in between makes the save refuse (stale) rather than be overwritten.
        $token = $this->parts->token(ContractPartName::PeopleAccounts);
        $stored = $this->boards->stored();
        $derived = $this->boards->derived($stored);
        $work = ContractBoards::merge($stored, $derived['blocks']);
        $edits = new CanvasEdits($work, [...$this->layout->read(), ...$derived['layout']], CanvasEdits::highestRef($work) + 1, [], $this->library->names());
        $card = $edits->idOfComponent(FieldValues::PEOPLE_COMPONENT) ?? throw new ContractRulesRefused('This contract has no Staff details field group. Add it on Structure first.');
        $taken = array_map(fn (array $field): string => mb_strtolower(trim((string) $field['label'])), $this->fieldsOf($edits->parts()[$part] ?? []));

        foreach ($labels as $label) {
            if (in_array(mb_strtolower(trim($label)), $taken, true)) {
                throw new ContractRulesRefused("Staff details already has a field named “{$label}”, and the import can’t fill it in. Choose Ignore it.");
            }

            $edits->saveField($card, null, ['type' => 'text', 'label' => $label]);
            $taken[] = mb_strtolower(trim($label));
        }

        $this->parts->saveMany([$part => [$edits->parts()[$part] ?? [], $token]], $edits->layout(), $by);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private function fieldsOf(array $blocks): array
    {
        foreach ($blocks as $block) {
            if (($block['data']['component'] ?? null) === FieldValues::PEOPLE_COMPONENT) {
                return array_values((array) ($block['data']['fields'] ?? []));
            }
        }

        return [];
    }
}
