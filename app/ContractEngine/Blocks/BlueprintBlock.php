<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\CheckoutFieldType;
use App\Enums\ContractPartName;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use Illuminate\Validation\Rule;

/**
 * A block the contract's own blueprint defines: a named set of fields, in any part (BP1). The
 * registry always holds it, so save, publish and rollback can read it, but the old builder's
 * picker does not offer it (BlockRegistry::pickerFor).
 *
 * A field is text, a pick list, a number (with `unit: cents` for money), a date, a yes or no, or a
 * relation to another blueprint block's field. A relation is only stored and checked in BP1:
 * App\ContractEngine\BlueprintRelations checks it across the whole contract. Labels and choices
 * are plain text, always shown escaped.
 */
final class BlueprintBlock extends Block
{
    public const TYPE = 'blueprint_block';

    public const RELATION = 'relation';

    public const MONEY_UNIT = 'cents';

    public const KINDS = ['one', 'many', 'many_to_many'];

    public const ICONS = ['tag', 'cube', 'user', 'users', 'building', 'truck', 'receipt', 'shield', 'star', 'document'];

    public const MAX_CHOICES = 50;

    /** What a block or field key looks like (a ULID the server issues; the snapshot checks the same). */
    public const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,40}$/';

    public function __construct(private readonly ContractPartName $in) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return 'Blueprint block';
    }

    public function description(): string
    {
        return 'A named set of fields this contract needs.';
    }

    public function part(): ContractPartName
    {
        return $this->in;
    }

    public function keyedLists(): array
    {
        return ['fields'];
    }

    /** A block is complete when it has a field, and every pick list has a choice. */
    public function isComplete(array $data): bool
    {
        if (($data['fields'] ?? []) === []) {
            return false;
        }

        foreach ($data['fields'] as $field) {
            if ($field['type'] === CheckoutFieldType::Choice->value && $field['choices'] === []) {
                return false;
            }
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'name' => self::text(),
            'icon' => ['required', Rule::in(self::ICONS)],
            'source' => ['nullable', 'array:library_block_id,version', 'filled'],
            'source.library_block_id' => ['required_with:source', 'integer', 'min:1'],
            'source.version' => ['required_with:source', 'integer', 'min:1'],
            'fields' => ['present', 'array', 'max:'.BlockRegistry::MAX_FIELDS_PER_PART],
            'fields.*.key' => ['nullable', 'string'],
            'fields.*.label' => self::text(),
            'fields.*.type' => ['required', Rule::in([...array_keys(CheckoutFieldType::options()), self::RELATION])],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.filled_by' => ['nullable', Rule::in(array_keys(FieldFilledBy::options()))],
            'fields.*.shows_on' => ['nullable', 'array', 'max:'.count(FieldShowsOn::cases())],
            'fields.*.shows_on.*' => ['string', Rule::in(array_keys(FieldShowsOn::options()))],
            'fields.*.choices' => ['nullable', 'array', 'max:'.self::MAX_CHOICES],
            'fields.*.choices.*' => ['required', 'string', 'max:'.self::MAX_TEXT, 'distinct:ignore_case'],
            'fields.*.unit' => ['nullable', Rule::in([self::MONEY_UNIT])],
            'fields.*.relation' => ['nullable', 'array:block,field,kind', 'filled'],
            'fields.*.relation.block' => ['required_with:fields.*.relation', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.relation.field' => ['required_with:fields.*.relation', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.relation.kind' => ['required_with:fields.*.relation', Rule::in(self::KINDS)],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'name', 'fields.*.label' => 'label', 'fields.*.type' => 'type'];
    }

    /**
     * Each field keeps only the settings its type uses.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        $fields = [];

        foreach ($data['fields'] as $field) {
            $tidy = ['key' => $field['key'] ?? null, 'label' => $field['label'], 'type' => $field['type'], 'required' => (bool) ($field['required'] ?? false)];

            if ($field['type'] === self::RELATION) {
                $relation = is_array($field['relation'] ?? null) ? $field['relation'] : [];
                $tidy['relation'] = isset($relation['block'], $relation['field'], $relation['kind']) ? ['block' => $relation['block'], 'field' => $relation['field'], 'kind' => $relation['kind']] : null;
            } else {
                $tidy += [
                    'filled_by' => $field['filled_by'] ?? null,
                    'shows_on' => array_values(array_unique($field['shows_on'] ?? [])),
                    'choices' => $field['type'] === CheckoutFieldType::Choice->value ? array_values($field['choices'] ?? []) : [],
                ];

                if ($field['type'] === CheckoutFieldType::Number->value && ($field['unit'] ?? null) === self::MONEY_UNIT) {
                    $tidy['unit'] = self::MONEY_UNIT;
                }
            }

            $fields[] = $tidy;
        }

        $tidy = ['name' => $data['name'], 'icon' => $data['icon'], 'fields' => $fields];

        $source = is_array($data['source'] ?? null) ? $data['source'] : [];

        if (isset($source['library_block_id'], $source['version'])) {
            $tidy['source'] = ['library_block_id' => $source['library_block_id'], 'version' => $source['version']];
        }

        return $tidy;
    }

    /** @param  array<string, mixed>  $data */
    public function check(array $data): void
    {
        foreach ($data['fields'] as $field) {
            $needs = $field['type'] === self::RELATION ? ($field['relation'] ?? null) !== null : ($field['filled_by'] ?? null) !== null;

            if (! $needs) {
                throw new ContractRulesRefused("The field “{$field['label']}” needs ".($field['type'] === self::RELATION ? 'a block and field to link to.' : 'who fills it in.'));
            }
        }
    }

    public function fields(): array
    {
        return [];
    }
}
