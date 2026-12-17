<?php

namespace App\ContractEngine\Guided;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use Lunar\Admin\Models\Staff;

/**
 * The "Notes" field group the guided assistant writes holds the team's own follow-up lines, so it is for staff only. The first version
 * showed it on the order form, where client staff would have read it. A contract made then gets it fixed when a staff member who may edit
 * it opens the contract: the group stops showing anywhere clients look, in one save through ContractParts::saveMany (the contract lock,
 * the permission check, the rules and the audit rows of a normal edit). It touches the draft side only and does nothing the second time.
 * Only the exact group the assistant makes is changed: its only field is the long-text "Notes" field, filled by Southern Uniforms.
 */
final class NotesStaffOnly
{
    public function __construct(private readonly ContractParts $parts, private readonly ContractBoards $boards) {}

    /** Is there a Notes group still shown to clients? Reads only. */
    public function pending(): bool
    {
        return $this->fixed($this->boards->stored()) !== [];
    }

    /** @return bool whether a group was changed */
    public function move(Staff $by): bool
    {
        // The tokens are read before the parts, so a change made by someone else in between makes the save refuse rather than be overwritten.
        $tokens = [];

        foreach (ContractPartName::cases() as $name) {
            $tokens[$name->value] = $this->parts->token($name);
        }

        $changes = [];

        foreach ($this->fixed($this->boards->stored()) as $part => $blocks) {
            $changes[$part] = [$blocks, $tokens[$part]];
        }

        if ($changes === []) {
            return false;
        }

        $this->parts->saveMany($changes, [], $by);

        return true;
    }

    /**
     * The parts that hold a Notes group shown to clients, with that group made staff only.
     *
     * @param  array<string, list<array<string, mixed>>>  $stored
     * @return array<string, list<array<string, mixed>>>
     */
    private function fixed(array $stored): array
    {
        $out = [];

        foreach ($stored as $part => $blocks) {
            foreach ($blocks as $at => $block) {
                $fields = (array) ($block['data']['fields'] ?? []);

                if (($block['type'] ?? null) !== BlueprintBlock::TYPE || isset($block['data']['component']) || ($block['data']['name'] ?? null) !== GuidedContract::NOTES
                    || count($fields) !== 1 || ($fields[0]['label'] ?? null) !== GuidedContract::NOTES || ($fields[0]['type'] ?? null) !== 'long_text'
                    || ($fields[0]['filled_by'] ?? null) !== 'southern_uniforms' || ($fields[0]['shows_on'] ?? []) === []) {
                    continue;
                }

                $blocks[$at]['data']['fields'][0]['shows_on'] = [];
                $out[$part] = $blocks;
            }
        }

        return $out;
    }
}
