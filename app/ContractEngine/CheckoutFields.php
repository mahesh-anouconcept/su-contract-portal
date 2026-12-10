<?php

namespace App\ContractEngine;

use App\Enums\CheckoutFieldType;
use App\Enums\FieldFilledBy;
use App\Models\ContractVersion;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The contract's own fields that the person ordering fills in at checkout, and their server-side
 * validation, built from the version's stored definitions only. Values the browser sends for any
 * other key are ignored. Labels and values are plain text, shown escaped.
 *
 * @phpstan-import-type Field from ContractSnapshot
 */
final class CheckoutFields
{
    public const MAX_LENGTH = 200;

    /**
     * The fields shown as inputs at checkout, in the contract's order.
     *
     * @return list<Field>
     */
    public static function forOrderer(ContractVersion $version): array
    {
        return array_values(array_filter(
            ContractSnapshot::customFields($version->snapshot),
            fn (array $field): bool => $field['filled_by'] === FieldFilledBy::Orderer->value,
        ));
    }

    /**
     * Validation rules for the checkout form, keyed `fields.<key>` (for a Form Request or a
     * Livewire form in 13A).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(ContractVersion $version): array
    {
        $rules = [];

        foreach (self::forOrderer($version) as $field) {
            $rules['fields.'.$field['key']] = [
                $field['required'] ? 'required' : 'nullable',
                ...match (CheckoutFieldType::from($field['type'])) {
                    CheckoutFieldType::Text => ['string', 'max:'.self::MAX_LENGTH],
                    CheckoutFieldType::Number => ['numeric', 'decimal:0,2', 'regex:/^-?\d{1,12}(\.\d{1,2})?$/'],
                    CheckoutFieldType::Date => ['date_format:Y-m-d'],
                    CheckoutFieldType::Choice => ['string', Rule::in($field['choices'])],
                    CheckoutFieldType::YesNo => ['boolean'],
                },
            ];
        }

        return $rules;
    }

    /**
     * Checks the values against the version's fields and returns what to store: each filled-in
     * field with its label copied from the version.
     *
     * @param  array<mixed>  $input  field key => value, as sent by the browser
     * @return list<array{key: string, label: string, type: string, value: string, shows_on: list<string>}>
     *
     * @throws ValidationException
     */
    public static function validate(ContractVersion $version, array $input): array
    {
        $fields = self::forOrderer($version);
        $known = array_map(
            fn (mixed $value): mixed => is_string($value) ? (ContractSnapshot::plain($value) === '' ? null : ContractSnapshot::plain($value)) : $value,
            array_intersect_key($input, array_flip(array_column($fields, 'key'))),
        );
        $names = [];

        foreach ($fields as $field) {
            $names['fields.'.$field['key']] = $field['label'];
        }

        $valid = Validator::make(['fields' => $known], self::rules($version), [], $names)->validate();
        $stored = [];

        foreach ($fields as $field) {
            $value = $valid['fields'][$field['key']] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $stored[] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'value' => $field['type'] === CheckoutFieldType::YesNo->value
                    ? (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No')
                    : ContractSnapshot::plain($value),
                'shows_on' => $field['shows_on'],
            ];
        }

        return $stored;
    }
}
