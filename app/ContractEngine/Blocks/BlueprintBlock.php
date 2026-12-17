<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Components\FieldValues;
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
 * A field is one of FieldSettings::TYPES: text, long text, a number (with `unit: cents` for money), a date, a pick list, a yes or no,
 * an email, a phone, a file upload, a colour, a relation or a component. Its type's settings are `settings`, `unique` and `private`
 * (App\ContractEngine\Components\FieldSettings). Only the five types checkout can ask reach it (ContractSnapshot::customFields). Its
 * answers to the plain questions are `from` (a pick list takes its choices from another field) and
 * `vary_by` (a number, money or yes or no differs for each choice of a pick list). Both are stored
 * as `{block, field}` keys; App\ContractEngine\BlueprintConnections checks them across the whole
 * contract. A card may bind to an engine block through `component` and its built-in fields through
 * `engine` (App\ContractEngine\Components\ComponentCatalogue sets both, never the browser). Labels and
 * choices are plain text, always shown escaped. `values` (field key => value) holds what Details holds for the fields people added to a
 * field group on the contract (Task CF); only ContractParts::saveValues() writes it, and a normal save keeps whatever is stored.
 */
final class BlueprintBlock extends Block
{
    public const TYPE = 'blueprint_block';

    public const MONEY_UNIT = 'cents';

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

    /** A card is complete when it has a field, and every pick list has a choice, takes them from another field, or is built in (the engine block holds the choices). */
    public function isComplete(array $data): bool
    {
        if (($data['fields'] ?? []) === []) {
            return false;
        }

        foreach ($data['fields'] as $field) {
            if ($field['type'] === CheckoutFieldType::Choice->value && $field['choices'] === [] && ($field['from'] ?? null) === null && ($field['engine'] ?? null) === null) {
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
            'component' => ['nullable', 'string', Rule::in(ComponentCatalogue::placeableKeys())],
            'source' => ['nullable', 'array:library_block_id,version', 'filled'],
            'source.library_block_id' => ['required_with:source', 'integer', 'min:1'],
            'source.version' => ['required_with:source', 'integer', 'min:1'],
            'values' => ['nullable', 'array', 'max:'.BlockRegistry::MAX_FIELDS_PER_PART],
            'fields' => ['present', 'array', 'max:'.BlockRegistry::MAX_FIELDS_PER_PART],
            'fields.*.key' => ['nullable', 'string'],
            'fields.*.label' => self::text(),
            'fields.*.type' => ['required', Rule::in(FieldSettings::TYPES)],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.filled_by' => ['required', Rule::in(array_keys(FieldFilledBy::options()))],
            'fields.*.shows_on' => ['nullable', 'array', 'max:'.count(FieldShowsOn::cases())],
            'fields.*.shows_on.*' => ['string', Rule::in(array_keys(FieldShowsOn::options()))],
            'fields.*.choices' => ['nullable', 'array', 'max:'.self::MAX_CHOICES],
            'fields.*.choices.*' => ['required', 'string', 'max:'.self::MAX_TEXT, 'distinct:ignore_case'],
            'fields.*.unit' => ['nullable', Rule::in([self::MONEY_UNIT])],
            'fields.*.engine' => ['nullable', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'fields.*.own' => ['nullable', 'boolean'],
            'fields.*.hidden' => ['nullable', 'boolean'],
            'fields.*.tip' => ['nullable', 'string', 'max:'.BuiltInFields::TIP_MAX],
            'fields.*.from' => ['nullable', 'array:block,field', 'filled'],
            'fields.*.from.block' => ['required_with:fields.*.from', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.from.field' => ['required_with:fields.*.from', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.vary_by' => ['nullable', 'array:block,field,set_in', 'filled'],
            'fields.*.vary_by.block' => ['nullable', 'required_with:fields.*.vary_by.field', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.vary_by.field' => ['nullable', 'required_with:fields.*.vary_by.block', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.vary_by.set_in' => ['nullable', 'prohibits:fields.*.vary_by.block,fields.*.vary_by.field', Rule::in([ComponentCatalogue::SET_IN])],
            ...FieldSettings::rules(),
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
            $type = $field['type'];
            $tidy = [
                'key' => $field['key'] ?? null, 'label' => $field['label'], 'type' => $type, 'required' => (bool) ($field['required'] ?? false),
                'filled_by' => $field['filled_by'],
                'shows_on' => array_values(array_unique($field['shows_on'] ?? [])),
                'choices' => $type === CheckoutFieldType::Choice->value ? array_values($field['choices'] ?? []) : [],
            ];

            if ($type === CheckoutFieldType::Number->value && ($field['unit'] ?? null) === self::MONEY_UNIT) {
                $tidy['unit'] = self::MONEY_UNIT;
            }

            if (($field['engine'] ?? null) !== null) {
                $tidy['engine'] = $field['engine'];
            }

            if (($field['own'] ?? false) === true) {
                $tidy['own'] = true;
            }

            $tidy = [...$tidy, ...BuiltInFields::tidy($field)];

            if (is_array($field['from'] ?? null)) {
                $tidy['from'] = ['block' => $field['from']['block'], 'field' => $field['from']['field']];
            }

            if (is_array($field['vary_by'] ?? null)) {
                $tidy['vary_by'] = isset($field['vary_by']['set_in'])
                    ? ['set_in' => $field['vary_by']['set_in']]
                    : ['block' => $field['vary_by']['block'] ?? null, 'field' => $field['vary_by']['field'] ?? null];
            }

            $fields[] = [...$tidy, ...FieldSettings::tidy($type, $field)];
        }

        $tidy = ['name' => $data['name'], 'icon' => $data['icon'], 'fields' => $fields];

        if (($data['component'] ?? null) !== null) {
            $tidy['component'] = $data['component'];
        }

        $values = FieldValues::clean($fields, (array) ($data['values'] ?? []), strict: false);

        if ($values !== []) {
            $tidy['values'] = $values;
        }

        $source = is_array($data['source'] ?? null) ? $data['source'] : [];

        if (isset($source['library_block_id'], $source['version'])) {
            $tidy['source'] = ['library_block_id' => $source['library_block_id'], 'version' => $source['version']];
        }

        return $tidy;
    }

    /**
     * The answers a field may carry. Their targets are checked across the whole contract by BlueprintConnections.
     *
     * @param  array<string, mixed>  $data
     */
    public function check(array $data): void
    {
        foreach ($data['fields'] as $field) {
            $type = $field['type'];
            $from = $field['from'] ?? null;
            $vary = $field['vary_by'] ?? null;
            FieldSettings::check($field);

            if ($from !== null && $type !== CheckoutFieldType::Choice->value) {
                throw new ContractRulesRefused("“{$field['label']}” can take its choices from another field only when it is a pick list.");
            }

            if ($vary !== null && ! in_array($type, [CheckoutFieldType::Number->value, CheckoutFieldType::YesNo->value], true)) {
                throw new ContractRulesRefused("“{$field['label']}” can be different for each… only when it is a number, money or yes or no.");
            }

            if ($from !== null && ($field['choices'] ?? []) !== []) {
                throw new ContractRulesRefused("“{$field['label']}” takes its choices from another field, so it keeps none of its own.");
            }

            if (($field['hidden'] ?? false) === true || ($field['tip'] ?? null) !== null) {
                $built = ($field['engine'] ?? null) !== null;

                if (! $built || (($field['hidden'] ?? false) === true && ! BuiltInFields::hideable($data['component'] ?? null, $field['engine']))) {
                    throw new ContractRulesRefused("“{$field['label']}” can’t be hidden or carry a help tip. ".BuiltInFields::ESSENTIAL);
                }
            }

            if (($field['engine'] ?? null) !== null && ($data['component'] ?? null) === null) {
                throw new ContractRulesRefused("“{$field['label']}” is built in, so it belongs only to a ready-made card.");
            }
        }
    }

    public function fields(): array
    {
        return [];
    }
}
