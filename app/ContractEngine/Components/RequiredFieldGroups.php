<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use Lunar\Admin\Models\Staff;

/**
 * Puts the required field groups (ComponentCatalogue: `required`) on the contract in context when it lacks them, and brings stored ready-made
 * cards up to date with the catalogue (CanvasEdits::bringUpToDate: a former name, a built-in field added later or moved away, and a value whose
 * question moved: CanvasEdits::carryOver). A group is added the
 * way the builder adds it (CanvasEdits::addComponent, the engine's own default block, no values filled in) and saved through
 * ContractParts::saveMany, so every rule, the audit rows and the permission check of a normal edit apply. Running it twice changes nothing.
 */
final class RequiredFieldGroups
{
    public function __construct(private readonly ContractParts $parts, private readonly CanvasLayout $layout, private readonly ContractBoards $boards, private readonly ComponentLibrary $library) {}

    /** @return list<string> the keys of the required field groups, in catalogue order */
    public static function keys(): array
    {
        return array_keys(array_filter(ComponentCatalogue::all(), fn (array $component): bool => $component['required'] && $component['placeable']));
    }

    /**
     * The required field groups this contract lacks, by key. Reads only; writes nothing.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return $this->lacking(ContractBoards::merge($this->boards->stored(), $this->boards->derived($this->boards->stored())['blocks']));
    }

    /**
     * The stored cards that are behind the catalogue (an old name, or a built-in field added later), by component key. Reads only.
     *
     * @return list<string>
     */
    public function outdated(): array
    {
        $stored = $this->boards->stored();
        $work = ContractBoards::merge($stored, $this->boards->derived($stored)['blocks']);
        $edits = new CanvasEdits($work, [], CanvasEdits::highestRef($work) + 1);

        $outdated = array_values(array_filter(array_keys(ComponentCatalogue::all()), fn (string $key): bool => $edits->bringUpToDate($key)));

        return self::carryOver($edits) && ! in_array('account_structure', $outdated, true) ? [...$outdated, 'account_structure'] : $outdated;
    }

    /** Values whose question moved: "Who signs in and orders?" takes the contract's Who can order answer when it has none yet. */
    private static function carryOver(CanvasEdits $edits): bool
    {
        return $edits->carryOver('who_can_order', StructureLimitsBlock::TYPE, StructureLimitsBlock::WHO_ORDERS, array_keys(StructureLimitsBlock::WHO_SIGNS_IN));
    }

    /**
     * @return list<string> the names of the field groups that were added or brought up to date
     */
    public function ensure(Staff $by, bool $keepRemoved = false): array
    {
        // The tokens are read before the parts, so a change made by someone else in between makes the save refuse (stale) rather than be overwritten.
        $tokens = [];

        foreach (ContractPartName::cases() as $name) {
            $tokens[$name->value] = $this->parts->token($name);
        }

        $stored = $this->boards->stored();
        $derived = $this->boards->derived($stored);
        $work = ContractBoards::merge($stored, $derived['blocks']);

        // A group with no default block (Client details, Contract period, Main admin, Invoices) is added as structure only: the card is there,
        // its values come later and the publisher lists them as missing. Nothing is made up.
        // On open ($keepRemoved), a group a person took off on purpose stays off; Go live still lists it as missing.
        $missing = array_values(array_diff($this->lacking($work), $keepRemoved ? app(FieldGroupControls::class)->removedComponents() : []));
        $edits = new CanvasEdits($work, [...$this->layout->read(), ...$derived['layout']], CanvasEdits::highestRef($work) + 1, [], $this->library->names());
        $added = array_map(fn (string $key): string => $edits->addComponent($key, [], true), $missing);
        // Placed by card id (the names above are for the caller): each added card goes to its natural place, not the end.
        $edits->placeInCatalogueOrder(array_values(array_filter(array_map(fn (string $key): ?string => $edits->idOfComponent($key), $missing))));

        // Cards stored before the catalogue changed are mapped onto it: "Account structure" becomes "People and places" and gains "Who signs
        // in and orders"; Who can order gives up that field. Its answer is carried into People and places' block when that has none yet.
        $label = fn (string $key): string => (string) (ComponentCatalogue::find($key)['label'] ?? $key);

        foreach (array_keys(ComponentCatalogue::all()) as $key) {
            $edits->bringUpToDate($key) && ! in_array($label($key), $added, true) && $added[] = $label($key);
        }

        self::carryOver($edits) && ! in_array($label('account_structure'), $added, true) && $added[] = $label('account_structure');

        if ($edits->touched() === []) {
            return [];
        }

        $changes = [];

        // A card derived for an older contract carries a temporary reference, and the layout above names every card by it. Its part is
        // saved too, so the reference is defined in this call (the first change stores the derived cards, as when an editor saves).
        $saving = [...$edits->touched(), ...array_keys(array_filter($derived['blocks']))];

        foreach (ContractPartName::cases() as $name) {
            if (in_array($name->value, $saving, true)) {
                $changes[$name->value] = [$edits->parts()[$name->value] ?? [], $tokens[$name->value]];
            }
        }

        $this->parts->saveMany($changes, $edits->layout(), $by);

        return $added;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $work
     * @return list<string>
     */
    private function lacking(array $work): array
    {
        $present = [];

        foreach ($work as $blocks) {
            foreach ($blocks as $block) {
                if (isset($block['data']['component'])) {
                    $present[] = $block['data']['component'];
                }
            }
        }

        return array_values(array_diff(self::keys(), $present, app(FieldGroupControls::class)->optionalComponents()));
    }
}
