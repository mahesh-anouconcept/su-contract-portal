<?php

namespace App\Filament\Staff\Support;

use App\ContractEngine\Blocks\AllowanceBlock;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractFlowSummary;
use App\Enums\CheckoutFieldType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One plain line about what a block holds right now, for its card in the builder (Figma 15:777).
 * Read-only and presentational: it formats values, it decides nothing. The caller escapes the text.
 */
final class BlockSummary
{
    private const SKIPPED = ['block_key', 'key'];

    /** @param array<string, mixed>|null $state the block's form state: `data` holds its values */
    public static function of(Block $block, ?array $state): string
    {
        $data = array_diff_key((array) ($state['data'] ?? $state ?? []), array_flip(self::SKIPPED));
        $data = array_filter($data, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        if ($block instanceof CustomFieldsBlock) {
            return self::fields((array) ($data['fields'] ?? []));
        }

        if ($data === []) {
            return 'Not filled in yet. Open it to set it up.';
        }

        if (in_array($block->type(), ['who_pays', 'approval', 'delivery', 'invoice_schedule'], true)) {
            $line = ContractFlowSummary::lines(['x' => [['type' => $block->type(), 'key' => '', 'data' => $data]]])[1] ?? null;

            if ($line !== null) {
                return $line;
            }
        }

        if ($block instanceof AllowanceBlock) {
            $months = (int) ($data['period_months'] ?? -1);
            $period = $months > 0 ? (AllowanceBlock::PERIODS[$months] ?? null) : null;

            return trim(($months === 0 ? 'Never resets: one allowance for the whole contract. ' : ($period === null ? '' : "Resets every {$period}. ")).(isset($data['cover_days']) ? 'Card items can be covered up to '.(int) $data['cover_days'].' days after delivery.' : ''));
        }

        return self::generic($data);
    }

    /** @param array<array-key, mixed> $fields */
    private static function fields(array $fields): string
    {
        if ($fields === []) {
            return 'No fields yet. Open it to add one.';
        }

        return collect($fields)->filter(fn (mixed $field): bool => is_array($field))->map(function (array $field): string {
            $type = CheckoutFieldType::tryFrom((string) ($field['type'] ?? ''))?->label() ?? 'Field';

            return trim((string) ($field['label'] ?? '')) === '' ? $type : "{$field['label']} ({$type})";
        })->take(4)->implode(' · ');
    }

    /** @param array<string, mixed> $data */
    private static function generic(array $data): string
    {
        return collect($data)->map(function (mixed $value, string $key): ?string {
            $label = Str::headline($key);

            return match (true) {
                is_bool($value) => $label.': '.($value ? 'yes' : 'no'),
                is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 => $label.': '.Carbon::parse($value)->format('j M Y'),
                is_scalar($value) => $label.': '.$value,
                is_array($value) => $label.': '.count($value).' set',
                default => null,
            };
        })->filter()->take(3)->implode(' · ');
    }
}
