<?php

namespace App\ContractEngine\Guided;

use App\Allowances\AllowanceRules;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\CanvasBoard;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldValues;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\NewContract;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Models\AllowanceGroup;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Builds a draft contract from the guided assistant's answers (plan 1c). It makes the contract the normal way (NewContract) and then sets
 * its Structure and values through the engine's own save paths (ContractParts::save and saveMany, CanvasEdits), so every rule, the
 * contract lock and the audit rows of a normal edit apply. All of it is one transaction: a refusal leaves no contract behind.
 *
 * Every answer is a real setting the engine acts on. A choice the engine can't do yet is not a choice (GuidedTree refuses it), so nothing is
 * written as a note in place of a setting. A limit counted in money makes the contract's money limit group; its amounts, like the items
 * amounts, are set in Allowance set-up.
 */
final class GuidedContract
{
    /** The name of the staff-only Notes field group that older guided contracts hold (NotesStaffOnly keeps it staff-only). Nothing writes it now. */
    public const NOTES = 'Notes';

    public const MONEY_LIMIT = 'Spending limit';

    public function __construct(private readonly ContractParts $parts, private readonly BlockRegistry $registry, private readonly CanvasLayout $layout, private readonly ContractBoards $boards, private readonly ComponentLibrary $library, private readonly NewContract $new, private readonly AllowanceRules $allowances) {}

    /**
     * @param  array<string, mixed>  $answers  as sent from the screen; checked here (GuidedTree::validate)
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function build(array $answers, Staff $by): Contract
    {
        $answers = GuidedTree::validate($answers);
        StaffActor::require($by, ContractParts::UPDATE_PERMISSION);

        return DB::transaction(function () use ($answers, $by): Contract {
            $contract = $this->new->create((string) $answers['name'], $by);
            app(ContractContext::class)->run($contract, function () use ($answers, $by): void {
                $this->setValues($answers, $by);
                $this->setStructure($answers, $by);
                in_array('money', (array) ($answers['unit'] ?? []), true) && $this->allowances->saveGroup(null, self::MONEY_LIMIT, [], $by, AllowanceGroup::MONEY);
            });

            return $contract;
        });
    }

    /**
     * The engine values the answers decide.
     *
     * @param  array<string, mixed>  $a
     */
    private function setValues(array $a, Staff $by): void
    {
        $branches = ($a['org'] ?? null) === 'branches';
        $one = ($a['org'] ?? null) === 'one';
        $pays = (string) $a['pays'];
        $above = $a['above'] ?? null;
        [$places, $first] = self::places($a);

        $this->setBlocks(ContractPartName::BasicInfo, ['client_details' => ['client_name' => $a['name']]], $by);

        $this->setBlocks(ContractPartName::PeopleAccounts, [
            'structure_limits' => ['levels' => $one ? 1 : 2, 'level_names' => $one ? ['Head office'] : ['Head office', $branches ? 'Branch' : 'Site'], 'clients_add_branches' => ! $one, 'max_branches' => null, 'max_users' => null, 'max_users_per_branch' => null, 'who_orders' => $a['who']],
            'branches' => ['label' => $branches ? 'Branch' : 'Site'],
        ], $by);

        $this->setBlocks(ContractPartName::Payments, [
            'who_pays' => ['payer_model' => $pays, 'card_extras_allowed' => $above === 'card'],
        ], $by);

        $this->setBlocks(ContractPartName::Ordering, [
            'approval' => match (true) {
                $pays === 'allowance' && in_array($above, array_keys(SetupChoices::OVER_APPROVER), true) => ['mode' => 'over_allocation_only', 'over_allocation_approver' => $above, 'expiry_days' => 14],
                $pays === 'employer' => ['mode' => (string) $a['appr'], 'over_allocation_approver' => null, 'expiry_days' => 14],
                default => ['mode' => 'none', 'over_allocation_approver' => null, 'expiry_days' => 14],
            },
        ], $by);

        $this->setBlocks(ContractPartName::Delivery, [
            'delivery' => ['destinations' => $places, 'default_destination' => $first],
        ], $by);
    }

    /**
     * The delivery places ticked, with the one offered first at checkout first. Every one is a place the engine has: GuidedTree refuses the
     * ones it can't do yet (set dates, head office).
     *
     * @param  array<string, mixed>  $a
     * @return array{list<string>, string}
     */
    private static function places(array $a): array
    {
        $ticked = array_values(array_intersect(array_keys(SetupChoices::DELIVERY), (array) ($a['goes'] ?? [])));
        $ticked === [] && $ticked = ['branch'];
        $first = isset($a['first']) && in_array($a['first'], $ticked, true) ? (string) $a['first'] : $ticked[0];

        return [[$first, ...array_values(array_diff($ticked, [$first]))], $first];
    }

    /**
     * The field groups the answers add and the built-in fields they hide, in one all-or-nothing save.
     *
     * @param  array<string, mixed>  $a
     */
    private function setStructure(array $a, Staff $by): void
    {
        $tokens = [];

        foreach (ContractPartName::cases() as $name) {
            $tokens[$name->value] = $this->parts->token($name);
        }

        $stored = $this->boards->stored();
        $derived = $this->boards->derived($stored);
        $work = ContractBoards::merge($stored, $derived['blocks']);
        $edits = new CanvasEdits($work, [...$this->layout->read(), ...$derived['layout']], CanvasEdits::highestRef($work) + 1, [], $this->library->names());
        $limit = $a['pays'] === 'allowance';
        $diff = (string) ($a['diff'] ?? 'same');

        if ($limit) {
            $edits->addComponent('allowance');
        }

        $staff = $edits->idOfComponent(FieldValues::PEOPLE_COMPONENT) ?? throw new ContractRulesRefused('This contract has no Staff details field group.');

        // Only the staff list the limit differs by is asked; the other built-in lists are hidden (they can be shown again in Structure).
        foreach (['department', 'job_title', 'employment_type'] as $engine) {
            $edits->saveField($staff, $this->fieldIdOf($edits, FieldValues::PEOPLE_COMPONENT, $engine), $engine === $diff ? [] : ['hidden' => true]);
        }

        // The card's "different for each" answer is one answer for the limit, whether it is counted in items, money or both.
        if ($limit && in_array($diff, ['department', 'job_title', 'employment_type'], true)) {
            $card = (string) $edits->idOfComponent('allowance');
            $edits->saveField($card, $this->fieldIdOf($edits, 'allowance', 'items_per_year'), ['mode' => 'vary', 'source' => ['card' => $staff, 'field' => $this->fieldIdOf($edits, FieldValues::PEOPLE_COMPONENT, $diff)]]);
        }

        $changes = [];

        foreach (array_unique([...$edits->touched(), ...array_keys(array_filter($derived['blocks']))]) as $part) {
            $changes[$part] = [$edits->parts()[$part] ?? [], $tokens[$part]];
        }

        $this->parts->saveMany($changes, $edits->layout(), $by);
    }

    private function fieldIdOf(CanvasEdits $edits, string $component, string $engine): string
    {
        foreach ($edits->parts() as $blocks) {
            foreach ($blocks as $block) {
                if (($block['data']['component'] ?? null) === $component) {
                    foreach ($block['data']['fields'] as $field) {
                        if (($field['engine'] ?? null) === $engine) {
                            return CanvasBoard::idOf($field);
                        }
                    }
                }
            }
        }

        throw new ContractRulesRefused('A built-in field is missing from this contract.');
    }

    /**
     * Sets the data of engine blocks of one part, keeping its field groups and its other blocks as stored. A block that is not there yet is
     * added. Each block's own rules check the data, and the engine checks the part again when it saves.
     *
     * @param  array<string, array<string, mixed>>  $data  block type => data
     */
    private function setBlocks(ContractPartName $name, array $data, Staff $by): void
    {
        $given = [];
        $seen = [];
        $part = $this->parts->all()[$name->value] ?? null;

        foreach ($part->blocks ?? [] as $block) {
            if ($block['type'] === BlueprintBlock::TYPE) {
                continue;
            }

            if (isset($data[$block['type']])) {
                $block['data'] = $this->registry->find($name, $block['type'])->validate($data[$block['type']]);
                $seen[] = $block['type'];
            }

            $given[] = $block;
        }

        foreach ($data as $type => $values) {
            in_array($type, $seen, true) || $given[] = ['type' => $type, 'key' => null, 'data' => $this->registry->find($name, $type)->validate($values)];
        }

        $this->parts->save($name, $given, $by, $this->parts->token($name));
    }
}
