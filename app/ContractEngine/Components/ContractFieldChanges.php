<?php

namespace App\ContractEngine\Components;

use App\Models\Audit;
use App\Models\ContractPart;

/**
 * Says, in plain words, which fields a saved change added to or removed from a contract's field groups (requirement STR-18). It reads only
 * the blocks before and after that the audit entry of a contract part already holds, so it keeps no log of its own.
 */
final class ContractFieldChanges
{
    /**
     * @return list<string> for example "Added the field “Locker” to Badges"; empty when the audit entry is not about a contract part or no field was added or removed
     */
    public static function describe(Audit $audit): array
    {
        if ($audit->auditable_type !== (new ContractPart)->getMorphClass() && $audit->auditable_type !== ContractPart::class) {
            return [];
        }

        $before = self::labels($audit->old_values['blocks'] ?? null);
        $after = self::labels($audit->new_values['blocks'] ?? null);
        $lines = [];

        foreach ($after as $card => $labels) {
            foreach (array_diff($labels, $before[$card] ?? []) as $label) {
                $lines[] = "Added the field “{$label}” to {$card}";
            }
        }

        foreach ($before as $card => $labels) {
            foreach (array_diff($labels, $after[$card] ?? []) as $label) {
                $lines[] = "Removed the field “{$label}” from {$card}";
            }
        }

        return $lines;
    }

    /**
     * @return array<string, list<string>> the field labels of each card, by card name
     */
    private static function labels(mixed $blocks): array
    {
        $blocks = is_string($blocks) ? json_decode($blocks, true) : $blocks;
        $cards = [];

        foreach (is_array($blocks) ? $blocks : [] as $block) {
            $data = is_array($block) ? ($block['data'] ?? null) : null;

            if (! is_array($data) || ! isset($data['name'], $data['fields']) || ! is_array($data['fields'])) {
                continue;
            }

            $cards[(string) $data['name']] = array_values(array_filter(array_map(fn (mixed $field): string => is_array($field) ? (string) ($field['label'] ?? '') : '', $data['fields']), fn (string $label): bool => $label !== ''));
        }

        return $cards;
    }
}
