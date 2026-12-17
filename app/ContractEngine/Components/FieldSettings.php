<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use Illuminate\Validation\Rule;

/**
 * What a blueprint field's type may carry besides its label (the Contract builder's "Basic settings" and "Advanced settings"):
 * - a pick list: `multiple` (more than one choice) and `display` (dropdown, buttons or tick boxes);
 * - a file upload: `types` from a SAFE list only (never SVG, HTML or programs), `max_mb` (2, 5 or 10: the server's cap is 10) and `multiple` (more than one file);
 * - a relation: `kind` (has one, has many, many to many) and `target` (the name of a library component);
 * - a component: `target` and `repeatable`;
 * - long text: `max_length`.
 * `unique` and `private` (staff only) are flags on the field itself. Only settings that differ from the default are stored, so a field
 * saved before this existed keeps the same stored shape. A Fill step (BP3) reads them; checkout does not (see ContractSnapshot::customFields).
 * One place checks them for a stored card (BlueprintBlock), a frozen snapshot (ContractSnapshot) and the library.
 */
final class FieldSettings
{
    /** Every type a field may have. Money is a number with `unit: cents`. */
    public const TYPES = ['text', 'long_text', 'number', 'date', 'choice', 'yes_no', 'email', 'phone', 'file', 'colour', 'relation', 'component'];

    /** The types checkout can ask and check today (CheckoutFieldType). Every other type waits for the Fill step. */
    public const CHECKOUT_TYPES = ['text', 'number', 'date', 'choice', 'yes_no'];

    public const DISPLAYS = ['dropdown' => 'Dropdown', 'buttons' => 'Buttons', 'checkboxes' => 'Tick boxes'];

    /** The only file kinds a field may accept: key => [label, extensions]. Nothing that can run or script (SVG, HTML, programs) is on it. */
    public const FILE_TYPES = [
        'pdf' => ['PDF', ['pdf']],
        'image' => ['Images (JPG, PNG, WebP)', ['jpg', 'jpeg', 'png', 'webp']],
        'spreadsheet' => ['Spreadsheets (CSV, Excel)', ['csv', 'xls', 'xlsx']],
        'word' => ['Word documents', ['doc', 'docx']],
    ];

    public const FILE_SIZES = [2, 5, 10];

    /** The server's cap on one file, whatever a contract asks for. */
    public const MAX_FILE_MB = 10;

    public const DEFAULT_FILE_MB = 5;

    public const RELATIONS = ['has_one' => 'has one', 'has_many' => 'has many', 'many_to_many' => 'many to many'];

    public const MAX_LENGTH = 5000;

    public const DEFAULT_LENGTH = 1000;

    /** Types a value can be unique for. */
    private const UNIQUE_TYPES = ['text', 'number', 'date', 'email', 'phone'];

    /**
     * Validation rules for a field list of a block, keyed `<list>.*.…`.
     *
     * @return array<string, mixed>
     */
    public static function rules(string $list = 'fields'): array
    {
        $at = $list.'.*.';

        return [
            $at.'unique' => ['nullable', 'boolean'],
            $at.'private' => ['nullable', 'boolean'],
            $at.'settings' => ['nullable', 'array:multiple,display,types,max_mb,kind,target,repeatable,max_length'],
            $at.'settings.multiple' => ['nullable', 'boolean'],
            $at.'settings.display' => ['nullable', Rule::in(array_keys(self::DISPLAYS))],
            $at.'settings.types' => ['nullable', 'array', 'max:'.count(self::FILE_TYPES)],
            $at.'settings.types.*' => ['string', Rule::in(array_keys(self::FILE_TYPES)), 'distinct'],
            $at.'settings.max_mb' => ['nullable', 'integer', Rule::in(self::FILE_SIZES)],
            $at.'settings.kind' => ['nullable', Rule::in(array_keys(self::RELATIONS))],
            $at.'settings.target' => ['nullable', 'string', 'max:60'],
            $at.'settings.repeatable' => ['nullable', 'boolean'],
            $at.'settings.max_length' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LENGTH],
        ];
    }

    /**
     * Puts what the field dialog sent onto a field: Required, Unique, Private and the type's settings, nothing else. Values are checked
     * afterwards, by the block's own rules (BlueprintBlock), so a wrong shape is refused there.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function apply(array $field, array $input): array
    {
        foreach (['required', 'unique', 'private'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $field[$flag] = filter_var($input[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $filledBy = FieldFilledBy::tryFrom((string) ($input['filled_by'] ?? ''));
        $own = ($field['engine'] ?? null) === null;

        if ($filledBy !== null && $own) {
            $field['filled_by'] = $filledBy->value;
        }

        // "Where it is used": only a field people added sets it; the valid places are FieldShowsOn's. It is chosen freely.
        if (is_array($input['shows_on'] ?? null) && $own) {
            $field['shows_on'] = array_values(array_unique(array_intersect(array_map('strval', $input['shows_on']), array_keys(FieldShowsOn::options()))));
        }

        // A field the person ordering fills in is asked on the order form: it is added when it is not there yet.
        if ($filledBy === FieldFilledBy::Orderer && $own) {
            $field['shows_on'] = array_values(array_unique([...($field['shows_on'] ?? []), FieldShowsOn::OrderForm->value]));
        }

        // A help tip: plain text, printed escaped. An empty tip takes it away.
        if (array_key_exists('tip', $input) && $own) {
            $tip = trim((string) $input['tip']);

            if (mb_strlen($tip) > BuiltInFields::TIP_MAX || preg_match('/\p{Cc}/u', str_replace(["\r", "\n"], ' ', $tip)) === 1) {
                throw new ContractRulesRefused('A help tip is plain text of up to '.BuiltInFields::TIP_MAX.' characters.');
            }

            $tip === '' ? ($field = array_diff_key($field, ['tip' => 1])) : ($field['tip'] = $tip);
        }

        if (is_array($input['settings'] ?? null)) {
            $field['settings'] = array_intersect_key($input['settings'], array_flip(['multiple', 'display', 'types', 'max_mb', 'kind', 'target', 'repeatable', 'max_length']));
        }

        return $field;
    }

    /**
     * The settings a type keeps, tidied, only where they differ from the default. Anything the type does not use is dropped here;
     * what the type needs and does not have is refused by check().
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public static function tidy(string $type, array $field): array
    {
        $given = is_array($field['settings'] ?? null) ? $field['settings'] : [];
        $kept = [];

        if ($type === 'choice') {
            if (($given['multiple'] ?? false) === true) {
                $kept['multiple'] = true;
            }

            if (isset($given['display']) && $given['display'] !== 'dropdown') {
                $kept['display'] = $given['display'];
            }
        } elseif ($type === 'file') {
            $kept['types'] = array_values(array_intersect(array_keys(self::FILE_TYPES), (array) ($given['types'] ?? [])));
            $kept['max_mb'] = (int) ($given['max_mb'] ?? self::DEFAULT_FILE_MB);

            if (($given['multiple'] ?? false) === true) {
                $kept['multiple'] = true;
            }
        } elseif ($type === 'relation') {
            $kept = ['kind' => $given['kind'] ?? null, 'target' => isset($given['target']) ? trim((string) $given['target']) : null];
        } elseif ($type === 'component') {
            $kept = ['target' => isset($given['target']) ? trim((string) $given['target']) : null];

            if (($given['repeatable'] ?? false) === true) {
                $kept['repeatable'] = true;
            }
        } elseif ($type === 'long_text' && isset($given['max_length']) && (int) $given['max_length'] !== self::DEFAULT_LENGTH) {
            $kept['max_length'] = (int) $given['max_length'];
        }

        $tidy = $kept === [] ? [] : ['settings' => $kept];

        if (($field['unique'] ?? false) === true) {
            $tidy['unique'] = true;
        }

        if (($field['private'] ?? false) === true) {
            $tidy['private'] = true;
        }

        return $tidy;
    }

    /**
     * What a field of this type must and must not have.
     *
     * @param  array<string, mixed>  $field  as validated (before tidy)
     *
     * @throws ContractRulesRefused
     */
    public static function check(array $field): void
    {
        $label = (string) ($field['label'] ?? 'This field');
        $type = (string) ($field['type'] ?? '');
        $given = is_array($field['settings'] ?? null) ? $field['settings'] : [];
        $allowed = match ($type) {
            'choice' => ['multiple', 'display'],
            'file' => ['types', 'max_mb', 'multiple'],
            'relation' => ['kind', 'target'],
            'component' => ['target', 'repeatable'],
            'long_text' => ['max_length'],
            default => [],
        };

        foreach (array_keys(array_filter($given, fn (mixed $value): bool => $value !== null && $value !== [])) as $setting) {
            if (! in_array($setting, $allowed, true)) {
                throw new ContractRulesRefused("“{$label}” has a setting its type doesn’t use.");
            }
        }

        if ($type === 'file') {
            if ((array) ($given['types'] ?? []) === []) {
                throw new ContractRulesRefused("Pick at least one kind of file “{$label}” accepts.");
            }

            if ((int) ($given['max_mb'] ?? self::DEFAULT_FILE_MB) > self::MAX_FILE_MB) {
                throw new ContractRulesRefused('A file can be at most '.self::MAX_FILE_MB.' MB.');
            }
        }

        if ($type === 'relation' && (! isset(self::RELATIONS[(string) ($given['kind'] ?? '')]) || trim((string) ($given['target'] ?? '')) === '')) {
            throw new ContractRulesRefused("Say how “{$label}” links, and to which component.");
        }

        if ($type === 'component' && trim((string) ($given['target'] ?? '')) === '') {
            throw new ContractRulesRefused("Say which component “{$label}” holds.");
        }

        if (($field['unique'] ?? false) === true && ! in_array($type, self::UNIQUE_TYPES, true)) {
            throw new ContractRulesRefused("“{$label}” can’t be unique: its type doesn’t allow it.");
        }
    }

    /**
     * The file extensions a file field accepts, from its settings (for the Fill step; never from the browser).
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function extensions(array $settings): array
    {
        $extensions = [];

        foreach ((array) ($settings['types'] ?? []) as $type) {
            array_push($extensions, ...(self::FILE_TYPES[$type][1] ?? []));
        }

        return $extensions;
    }

    /**
     * Does checkout ask this field today? Only the types it can check, one answer, and not staff-only.
     *
     * @param  array<string, mixed>  $field
     */
    public static function askedAtCheckout(array $field): bool
    {
        return in_array($field['type'], self::CHECKOUT_TYPES, true)
            && ($field['private'] ?? false) !== true
            && ! (($field['settings']['multiple'] ?? false) === true);
    }
}
