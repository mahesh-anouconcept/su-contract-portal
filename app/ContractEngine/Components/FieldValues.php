<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\Enums\FieldFilledBy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What a value of a field people added may be, by the field's type. One place for the two homes of a value: the contract (a field
 * group's `data.values`) and a person (`contract_user.field_values`). A built-in field (`engine`) never gets a free value.
 * Types: text (up to 200 characters), long text (up to 2000), number, money (integer cents), date (Y-m-d), yes or no, pick list
 * (one of its choices, or a subset when it takes more than one), email, phone (up to 30 characters) and colour (#rrggbb).
 * File, relation and component fields wait for a later step, and so does a pick list that takes its choices from another field.
 */
final class FieldValues
{
    public const MAX_TEXT = 200;

    public const MAX_LONG_TEXT = 2000;

    public const MAX_PHONE = 30;

    /** What a field type that waits for a later step says. */
    public const LATER = ['file' => 'File fields are added in a later step.', 'relation' => 'Relation fields are added in a later step.', 'component' => 'Component fields are added in a later step.'];

    /** The one home of a field's value on the Details tab. */
    public const CONTRACT = 'contract';

    public const PERSON = 'person';

    public const ORDER_FORM = 'order_form';

    /** The field group whose fields are asked for each person. */
    public const PEOPLE_COMPONENT = 'staff_details';

    /**
     * Can a value of this field be entered today? Not a built-in field, not a type that waits, not a pick list with borrowed choices.
     *
     * @param  array<string, mixed>  $field
     */
    public static function enterable(array $field): bool
    {
        return ($field['engine'] ?? null) === null
            && ! isset(self::LATER[(string) ($field['type'] ?? '')])
            && ($field['from'] ?? null) === null
            && is_string($field['key'] ?? null);
    }

    /**
     * Where this field's value is entered: on the order form, for each person, or on the contract's Details tab.
     *
     * @param  array<string, mixed>  $field
     */
    public static function home(array $field, bool $perPerson): string
    {
        return match (true) {
            ($field['filled_by'] ?? null) === FieldFilledBy::Orderer->value => self::ORDER_FORM,
            $perPerson => self::PERSON,
            default => self::CONTRACT,
        };
    }

    /**
     * Laravel rules for one field's value.
     *
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    public static function rules(array $field): array
    {
        $type = (string) $field['type'];
        $choices = array_values((array) ($field['choices'] ?? []));
        $money = $type === 'number' && ($field['unit'] ?? null) === BlueprintBlock::MONEY_UNIT;

        return match (true) {
            $money => ['integer', 'min:0', 'max:'.Block::MAX_CENTS],
            $type === 'number' => ['numeric', 'min:-1000000000', 'max:1000000000'],
            $type === 'long_text' => ['string', 'max:'.min(self::MAX_LONG_TEXT, (int) ($field['settings']['max_length'] ?? self::MAX_LONG_TEXT))],
            $type === 'date' => ['date_format:Y-m-d'],
            $type === 'yes_no' => ['boolean'],
            $type === 'email' => ['email:rfc', 'max:'.self::MAX_TEXT],
            $type === 'phone' => ['string', 'max:'.self::MAX_PHONE, 'regex:/^[0-9+()\-.\s]+$/'],
            $type === 'colour' => ['string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            $type === 'choice' && ($field['settings']['multiple'] ?? false) === true => ['array', 'max:'.max(1, count($choices))],
            $type === 'choice' => ['string', Rule::in($choices)],
            default => ['string', 'max:'.self::MAX_TEXT],
        };
    }

    /**
     * Checks the values given for these fields and returns the clean ones, keyed by field key. A blank value is left out (the field is
     * empty). Fields that can't be entered and keys that are no field are dropped. When `$strict` is false a value that fails its
     * type is dropped too; when true, the first refusals are thrown, each on its field's key.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function clean(array $fields, array $input, bool $strict = true): array
    {
        $input = Block::strip($input);
        $rules = [];
        $names = [];
        $fields = array_values(array_filter($fields, fn (array $field): bool => self::enterable($field)));

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $rules[$key] = ['nullable', ...self::rules($field)];
            $names[$key] = (string) $field['label'];

            if (($field['type'] === 'choice') && ($field['settings']['multiple'] ?? false) === true) {
                $rules[$key.'.*'] = ['string', Rule::in(array_values((array) ($field['choices'] ?? [])))];
            }

            if ($strict && ($field['required'] ?? false) === true && $field['type'] !== 'yes_no') {
                $rules[$key][0] = 'required';
            }
        }

        $given = [];

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $value = $input[$key] ?? null;
            $given[$key] = $value === '' || $value === [] ? null : $value;
        }

        $validator = Validator::make($given, $rules, [], $names);

        if ($strict) {
            $validator->validate();
        }

        $failed = $strict ? [] : array_keys($validator->errors()->messages());
        $failed = array_unique(array_map(fn (string $path): string => explode('.', $path)[0], $failed));
        $clean = [];

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $value = $given[$key];

            if ($value === null || in_array($key, $failed, true)) {
                continue;
            }

            $clean[$key] = self::cast($field, $value);
        }

        return $clean;
    }

    /**
     * The value as it is stored: whole cents, a number, a real boolean, a list of choices.
     *
     * @param  array<string, mixed>  $field
     */
    private static function cast(array $field, mixed $value): mixed
    {
        $type = (string) $field['type'];

        return match (true) {
            $type === 'number' && ($field['unit'] ?? null) === BlueprintBlock::MONEY_UNIT => (int) $value,
            $type === 'number' => $value + 0,
            $type === 'yes_no' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            $type === 'choice' && is_array($value) => array_values(array_unique(array_map('strval', $value))),
            default => (string) $value,
        };
    }
}
