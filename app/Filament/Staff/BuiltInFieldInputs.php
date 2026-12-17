<?php

namespace App\Filament\Staff;

use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TagsInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;

/**
 * What a contract changed on a built-in field (BuiltInFields: its name, hidden, required and help tip) applied to the inputs of the engine
 * block's Details card. The block keeps its own rules; this only changes what the card shows. A hidden input is not shown and, being hidden,
 * is not checked by the form; its stored value is kept as it is. The tip is set as the input's (i) tooltip, which Filament prints escaped.
 */
final class BuiltInFieldInputs
{
    /**
     * @param  list<Component>  $components  the block's inputs (changed in place)
     * @param  array<string, array{label: string, original: string, hidden: bool, required: bool, tip: string|null}>  $settings  BuiltInFields::in()
     */
    public static function apply(array $components, ?string $component, array $settings): void
    {
        if ($component === null) {
            return;
        }

        $byInput = [];

        foreach (ComponentCatalogue::engineFields($component) as $key => $field) {
            if (isset($settings["{$component}.{$key}"])) {
                $byInput[BuiltInFields::formKey($component, $key)] = $settings["{$component}.{$key}"];
            }
        }

        self::walk($components, $byInput);
    }

    /**
     * A list of tags is chips with one "+ Add" chip, so its empty box says "+ Add" (the Details step's lists, edited in place).
     *
     * @param  array<int|string, mixed>  $components  the block's inputs (changed in place)
     */
    public static function chipsWithAdd(array $components): void
    {
        foreach ($components as $input) {
            if (! $input instanceof Component) {
                continue;
            }

            $input instanceof TagsInput && $input->placeholder('+ Add');
            $children = $input->getDefaultChildComponents();
            $children instanceof Schema || self::chipsWithAdd($children);
        }
    }

    /**
     * @param  array<int|string, mixed>  $components
     * @param  array<string, array{label: string, original: string, hidden: bool, required: bool, tip: string|null}>  $byInput
     */
    private static function walk(array $components, array $byInput): void
    {
        foreach ($components as $input) {
            if (! $input instanceof Component) {
                continue;
            }

            if ($input instanceof Field && isset($byInput[$input->getName()])) {
                $set = $byInput[$input->getName()];
                // Only a name the contract changed replaces the block's own label.
                $set['label'] === $set['original'] || $input->label($set['label']);
                $set['tip'] === null || $input->hintIcon('heroicon-o-information-circle', tooltip: $set['tip']);
                $set['required'] && $input->required();
                $set['hidden'] && $input->hidden();
            }

            $children = $input->getDefaultChildComponents();
            $children instanceof Schema || self::walk($children, $byInput);
        }
    }
}
