<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlockRegistry;
use App\Enums\ContractGroup;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Models\ContractVersion;

/**
 * What state each group of the contract editor is in, worked out from the stored draft and nothing else (never
 * from a saved flag): Done, Defaults set, Needs work (with each missing item and the field it belongs to) or Not started.
 * Read only: it has no say over what the person may do.
 *
 * @phpstan-type Item array{part: string, type: string, field: string|null, reason: string}
 * @phpstan-type State array{state: 'done'|'defaults'|'needs_work'|'not_started', items: list<Item>, summary: string}
 */
final class ContractGroups
{
    public function __construct(private readonly BlockRegistry $registry, private readonly ContractPublisher $publisher) {}

    /**
     * @return array<string, State> state by group value
     */
    public function all(): array
    {
        $parts = ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value);
        $firstPublish = ! ContractVersion::query()->exists();
        $states = [];

        foreach (ContractGroup::cases() as $group) {
            $states[$group->value] = $this->state($group, $parts->map(fn (ContractPart $part): array => $part->blocks)->all(), $firstPublish);
        }

        return $states;
    }

    /**
     * @param  array<string, list<array{type: string, key: string, data: array<string, mixed>}>>  $parts
     * @return State
     */
    public function state(ContractGroup $group, array $parts, bool $firstPublish): array
    {
        $items = [];
        $started = false;

        foreach ($group->blocks() as $partValue => $types) {
            $part = ContractPartName::from($partValue);
            $stored = collect($parts[$partValue] ?? [])->keyBy('type');

            foreach ($types as $type) {
                $definition = $this->registry->forPart($part)[$type] ?? null;

                if ($definition === null) {
                    continue;
                }

                $block = $stored->get($type);
                $started = $started || $block !== null;

                if ($block === null) {
                    if ($definition->required()) {
                        // A block not saved yet still lists the fields it needs, so the person sees exactly what to fill in.
                        $fields = $definition->incompleteFields([]);

                        foreach ($fields as $field => $reason) {
                            $items[] = ['part' => $partValue, 'type' => $type, 'field' => (string) $field, 'reason' => $reason];
                        }

                        if ($fields === []) {
                            $items[] = ['part' => $partValue, 'type' => $type, 'field' => null, 'reason' => "Add the “{$definition->label()}” block."];
                        }
                    }

                    continue;
                }

                $fields = $definition->incompleteFields($block['data']);

                foreach ($fields as $field => $reason) {
                    $items[] = ['part' => $partValue, 'type' => $type, 'field' => (string) $field, 'reason' => $reason];
                }

                if ($fields === [] && ! $definition->isComplete($block['data'])) {
                    $items[] = ['part' => $partValue, 'type' => $type, 'field' => null, 'reason' => "Finish the “{$definition->label()}” block."];
                }
            }
        }

        foreach ($this->blockers($group, $firstPublish) as $reason) {
            $items[] = ['part' => $group->blocks() === [] ? '' : (string) array_key_first($group->blocks()), 'type' => '', 'field' => null, 'reason' => $reason];
        }

        if ($items !== []) {
            return ['state' => $started ? 'needs_work' : 'not_started', 'items' => $items, 'summary' => $started ? $this->needsWorkLine($items) : 'Not started'];
        }

        if (! $started) {
            return ['state' => 'defaults', 'items' => [], 'summary' => 'Defaults set'];
        }

        return ['state' => 'done', 'items' => [], 'summary' => 'Done'];
    }

    /** "Who pays is empty" for one empty field, "N required items" otherwise. */
    private function needsWorkLine(array $items): string
    {
        $field = count($items) === 1 ? $items[0]['field'] : null;

        if ($field !== null) {
            $label = ['payer_model' => 'Who pays', 'payment_terms_days' => 'Payment terms', 'recipient_email' => 'Recipient email', 'abn' => 'ABN', 'contact_name' => 'Contact name', 'contact_email' => 'Contact email'][$field] ?? ucfirst(str_replace('_', ' ', preg_replace('/_days$/', '', $field)));

            return $label.' is empty';
        }

        return count($items).' required '.(count($items) === 1 ? 'item' : 'items');
    }

    /**
     * What stops the first publish beyond the rule blocks, in the group it belongs to.
     *
     * @return list<string>
     */
    private function blockers(ContractGroup $group, bool $firstPublish): array
    {
        if (! $firstPublish) {
            return [];
        }

        return match ($group) {
            ContractGroup::Catalogue => $this->publisher->hasProducts() ? [] : ['Add at least one product to the contract’s catalogue.'],
            ContractGroup::Accounts => $this->publisher->hasMainAdmin() ? [] : ['Choose the main admin: invite them or add them to a head office.'],
            default => [],
        };
    }
}
