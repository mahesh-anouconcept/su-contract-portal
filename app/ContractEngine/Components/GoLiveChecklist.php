<?php

namespace App\ContractEngine\Components;

use App\Allowances\AllowanceLimits;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ContractPartName;

/**
 * What stops the contract in context going live, in the words of the screen: the field group, and what is missing in it. It reads the same
 * facts as the publisher (a required block that is absent or unfinished, the first-publish blockers) and names the field group that holds each.
 *
 * `where` says which place fixes it: `structure` (the field group is not on the contract), `details` (its values are missing), `people`
 * (the main admin) or `catalogue` (products).
 */
final class GoLiveChecklist
{
    /** What a person must give for a field group whose block holds values only they can provide (the labels of its built-in fields that are required). */
    private const NEEDS = [
        'client_details' => 'enter the client name',
        'access_ceiling' => 'choose what they can do',
        'structure_limits' => 'choose who signs in and orders',
        'invoice_schedule' => 'choose how often, and who gets them',
        'contract_dates' => 'choose the last day of ordering',
        'staff_details' => 'choose the departments and job titles',
        'branches' => 'enter the site name and address',
        'allowance' => 'choose how much each person may order',
        'who_can_order' => 'choose how long an order can be changed',
        'delivery' => 'choose where orders go and how freight is charged',
        'returns' => 'choose the days to return and the reasons',
    ];

    public function __construct(private readonly BlockRegistry $registry, private readonly ContractBoards $boards, private readonly ContractPublisher $publisher) {}

    /**
     * @return list<array{group: string, text: string, where: string}>
     */
    public function items(): array
    {
        $stored = $this->boards->stored();
        $cards = ComponentCatalogue::all();
        $present = [];

        foreach (ContractBoards::merge($stored, $this->boards->derived($stored)['blocks']) as $blocks) {
            foreach ($blocks as $block) {
                if (isset($block['data']['component'])) {
                    $present[$block['data']['component']] = true;
                }
            }
        }

        $items = [];

        foreach (ContractPartName::cases() as $part) {
            $blocks = $stored[$part->value] ?? [];
            $reasons = $this->registry->missing($part, $blocks);

            if ($reasons === []) {
                continue;
            }

            $handled = false;

            foreach ($this->registry->forPart($part) as $type => $definition) {
                $component = $this->componentOf($type);
                $block = collect($blocks)->firstWhere('type', $type);
                $unfinished = $block === null ? $definition->required() : ! $definition->isComplete($block['data']);

                if (! $unfinished) {
                    continue;
                }

                $handled = true;

                if ($component === null) {
                    // The product selection is the catalogue, not a field group.
                    $items[] = $type === 'products'
                        ? ['group' => 'Products', 'text' => 'add at least one product to this contract’s catalogue', 'where' => 'catalogue']
                        : ['group' => $definition->label(), 'text' => 'finish its settings', 'where' => 'details'];

                    continue;
                }

                $label = $cards[$component]['label'];
                $items[] = isset($present[$component])
                    ? ['group' => $label, 'text' => self::needs($component, $type), 'where' => 'details']
                    : ['group' => $label, 'text' => 'add this field group', 'where' => 'structure'];
            }

            foreach (BuiltInFields::missing($blocks) as $reason) {
                $handled = true;
                $items[] = [...$reason, 'where' => 'details'];
            }

            // A part with no block at all (nothing chosen): name the field group it asks for.
            if (! $handled && $blocks === []) {
                $items[] = $this->forEmptyPart($part, $present, $cards);
            }
        }

        // Settings kept from before that are not one of the current choices are never changed for the person: they must choose.
        $data = [];

        foreach ($stored as $blocks) {
            foreach ($blocks as $block) {
                $block['type'] !== BlueprintBlock::TYPE && $data[$block['type']] = $block['data'];
            }
        }

        foreach (SetupChoices::problems($data, AllowanceLimits::isSet()) as $problem) {
            $items[] = ['group' => $cards[$problem['component']]['label'], 'text' => $problem['text'], 'where' => 'details'];
        }

        foreach ($this->publisher->missing()[ContractPartName::Invoices->value] ?? [] as $reason) {
            $reason === InvoiceScheduleBlock::NO_CONTACT_EMAIL && $items[] = ['group' => $cards['invoices']['label'], 'text' => lcfirst($reason), 'where' => 'details'];
        }

        foreach ($this->publisher->blockers() as $reason) {
            if (str_contains($reason, 'product')) {
                if (! collect($items)->contains('where', 'catalogue')) {
                    $items[] = ['group' => 'Products', 'text' => 'add at least one product to this contract’s catalogue', 'where' => 'catalogue'];
                }
            } else {
                // First in its group, so the line reads "choose who it is and what they can do".
                $first = array_search('Main admin', array_column($items, 'group'), true);
                array_splice($items, $first === false ? count($items) : $first, 0, [['group' => 'Main admin', 'text' => 'choose who it is', 'where' => 'people']]);
            }
        }

        return $items;
    }

    /**
     * One entry per field group, so a group named twice reads as one line: "choose who it is and what they can do". The other keys of
     * the group's first entry are kept.
     *
     * @template T of array{group: string, text: string}
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    public static function grouped(array $items): array
    {
        $by = [];

        foreach ($items as $item) {
            $by[$item['group']][] = $item;
        }

        return array_values(array_map(function (array $same): array {
            $texts = array_column($same, 'text');
            $choices = count($texts) > 1 && count(array_filter($texts, fn (string $text): bool => str_starts_with($text, 'choose ') && ! str_contains($text, ', or '))) === count($texts);

            return [...$same[0], 'text' => $choices
                ? 'choose '.implode(' and ', array_map(fn (string $text): string => substr($text, 7), $texts))
                : implode('; ', $texts)];
        }, $by));
    }

    /** True when every required field group is on the contract (the Setup guide's Structure tick). */
    public function structureComplete(): bool
    {
        $stored = $this->boards->stored();
        $present = [];

        foreach (ContractBoards::merge($stored, $this->boards->derived($stored)['blocks']) as $blocks) {
            foreach ($blocks as $block) {
                $present[] = $block['data']['component'] ?? null;
            }
        }

        return array_diff(RequiredFieldGroups::keys(), $present, app(FieldGroupControls::class)->optionalComponents()) === [];
    }

    private function componentOf(string $blockType): ?string
    {
        foreach (ComponentCatalogue::all() as $key => $component) {
            if ($component['block'] === $blockType && $component['placeable']) {
                return $key;
            }
        }

        return null;
    }

    private static function needs(string $component, string $blockType): string
    {
        $block = ComponentCatalogue::find($component)['block'] ?? $blockType;

        if (isset(self::NEEDS[$block])) {
            return self::NEEDS[$block];
        }

        $labels = array_values(array_map(fn (array $field): string => $field['label'], array_filter(ComponentCatalogue::engineFields($component), fn (array $field): bool => ($field['reserved'] ?? false) !== true)));

        return $labels === [] ? 'finish its settings' : 'choose '.implode(' and ', array_map('lcfirst', array_slice($labels, 0, 2)));
    }

    /**
     * @param  array<string, true>  $present
     * @param  array<string, array<string, mixed>>  $cards
     * @return array{group: string, text: string, where: string}
     */
    private function forEmptyPart(ContractPartName $part, array $present, array $cards): array
    {
        $key = match ($part) {
            ContractPartName::PeopleAccounts => 'staff_details',
            default => null,
        };

        if ($key === null) {
            return ['group' => $part->label(), 'text' => 'add this field group', 'where' => 'structure'];
        }

        return isset($present[$key])
            ? ['group' => $cards[$key]['label'], 'text' => self::needs($key, $key), 'where' => 'details']
            : ['group' => $cards[$key]['label'], 'text' => 'add this field group', 'where' => 'structure'];
    }
}
