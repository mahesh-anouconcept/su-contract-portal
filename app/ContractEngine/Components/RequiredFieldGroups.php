<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use Lunar\Admin\Models\Staff;

/**
 * Puts the required field groups (ComponentCatalogue: `required`) on the contract in context when it lacks them. A group is added the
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
     * @return list<string> the names of the field groups that were added
     */
    public function ensure(Staff $by): array
    {
        $stored = $this->boards->stored();
        $derived = $this->boards->derived($stored);
        $work = ContractBoards::merge($stored, $derived['blocks']);
        $present = [];

        foreach ($work as $blocks) {
            foreach ($blocks as $block) {
                if (isset($block['data']['component'])) {
                    $present[] = $block['data']['component'];
                }
            }
        }

        // A group with no default block (Client details, Contract period, Main admin, Invoices) is added as structure only: the card is there,
        // its values come later and the publisher lists them as missing. Nothing is made up.
        $missing = array_values(array_diff(self::keys(), $present));

        if ($missing === []) {
            return [];
        }

        $edits = new CanvasEdits($work, [...$this->layout->read(), ...$derived['layout']], CanvasEdits::highestRef($work) + 1, [], $this->library->names());
        $added = array_map(fn (string $key): string => $edits->addComponent($key, [], true), $missing);

        $changes = [];

        foreach (ContractPartName::cases() as $name) {
            if (in_array($name->value, $edits->touched(), true)) {
                $changes[$name->value] = [$edits->parts()[$name->value] ?? [], $this->parts->token($name)];
            }
        }

        $this->parts->saveMany($changes, $edits->layout(), $by);

        return $added;
    }
}
