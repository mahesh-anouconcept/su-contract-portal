<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Components\FieldValues;
use App\Enums\CheckoutFieldType;
use App\Enums\DeliveryDestination;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use Illuminate\Support\Str;

/**
 * Checks and tidies a contract's parts before they are frozen as a version, and reads the parts
 * the engine uses back out of a stored snapshot.
 *
 * The shape follows task 8: parts (in the contract's reading order), each an ordered list of
 * blocks `{type, key, data}`. This task checks the blocks it acts on, the Delivery block and the
 * custom fields block, strictly: unknown settings are dropped, labels are plain text. Other
 * blocks keep their data as task 8's block registry checked it. Time windows sit beside the parts.
 *
 * @phpstan-type Field array{key: string, label: string, type: string, filled_by: string, shows_on: list<string>, required: bool, choices: list<string>}
 * @phpstan-type Block array{type: string, key: string, data: array<string, mixed>}
 * @phpstan-type Snapshot array{parts: array<string, list<Block>>, windows: array<string, int>}
 */
final class ContractSnapshot
{
    /** Task 8's parts, in the order a contract is read. */
    public const PARTS = [
        'basic_info', 'people_accounts', 'client_access', 'products_prices', 'ordering',
        'payments', 'delivery', 'returns', 'invoices',
    ];

    public const DELIVERY_BLOCK = 'delivery';

    public const CUSTOM_FIELDS_BLOCK = 'custom_fields';

    public const HELP_BLOCK = 'help_contact';

    public const MAX_BLOCKS_PER_PART = 20;

    public const MAX_FIELDS_PER_PART = 30;

    public const MAX_LABEL_LENGTH = 60;

    public const MAX_CHOICES = 50;

    /** Each window: [default, minimum, maximum]. */
    public const WINDOWS = [
        'order_edit_hours' => [24, 0, 720],
        'return_days' => [30, 0, 365],
        'approval_expiry_days' => [14, 1, 90],
        'cover_days' => [60, 0, 365],
    ];

    /**
     * @param  array<mixed>  $parts
     * @param  array<mixed>  $windows
     * @return Snapshot
     */
    public static function make(array $parts, array $windows = []): array
    {
        $unknown = array_diff(array_map('strval', array_keys($parts)), self::PARTS);

        if ($unknown !== []) {
            throw new ContractRulesRefused('This contract has a part the portal doesn’t know.');
        }

        $keys = [];
        $tidy = [];

        foreach (self::PARTS as $part) {
            $blocks = $parts[$part] ?? [];

            if (! is_array($blocks) || ! array_is_list($blocks) || count($blocks) > self::MAX_BLOCKS_PER_PART) {
                throw new ContractRulesRefused('A part can hold at most '.self::MAX_BLOCKS_PER_PART.' blocks.');
            }

            $tidy[$part] = [];

            foreach ($blocks as $block) {
                $tidy[$part][] = self::block($part, $block, $keys);
            }

            self::assertFieldLimit($tidy[$part]);
        }

        $delivery = array_filter($tidy['delivery'], fn (array $block): bool => $block['type'] === self::DELIVERY_BLOCK);

        if (count($delivery) !== 1) {
            throw new ContractRulesRefused('A contract needs one delivery rule: say where its orders can go.');
        }

        return ['parts' => $tidy, 'windows' => self::windows($windows)];
    }

    /**
     * Where orders can go, in the contract's order (the first is the default).
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<DeliveryDestination>
     */
    public static function deliveryDestinations(array $snapshot): array
    {
        foreach ($snapshot['parts']['delivery'] ?? [] as $block) {
            if ($block['type'] === self::DELIVERY_BLOCK) {
                return array_map(fn (string $value): DeliveryDestination => DeliveryDestination::from($value), $block['data']['destinations']);
            }
        }

        return [];
    }

    /**
     * Every custom field in the contract, in part and block order. A blueprint card's fields come out in the same shape
     * (no `unit`, no answers), which is how they reach checkout. Built-in fields (`engine`) never do: the engine reads
     * them from its own block. Neither do the types checkout cannot ask yet (long text, email, phone, file, colour, relation, component),
     * a staff-only field, or a pick list that takes more than one choice: they wait for the Fill step (BP3). A pick list that takes its choices from another field gets them from that field when they
     * are typed or held by an engine block, and is left out while it has none (it cannot be answered before Fill, BP3).
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<Field>
     */
    public static function customFields(array $snapshot): array
    {
        $fields = [];
        $sources = null;

        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === self::CUSTOM_FIELDS_BLOCK) {
                    array_push($fields, ...$block['data']['fields']);
                } elseif ($block['type'] === BlueprintBlock::TYPE) {
                    foreach ($block['data']['fields'] as $field) {
                        if (($field['engine'] ?? null) !== null || ! FieldSettings::askedAtCheckout($field)) {
                            continue;
                        }

                        $choices = $field['choices'];

                        if (($field['from'] ?? null) !== null) {
                            $sources ??= self::choiceSources($snapshot);
                            $choices = $sources[$field['from']['block'].'|'.$field['from']['field']] ?? [];

                            if ($choices === []) {
                                continue;
                            }
                        }

                        $fields[] = [
                            'key' => $field['key'], 'label' => $field['label'], 'type' => $field['type'], 'filled_by' => $field['filled_by'],
                            'shows_on' => $field['shows_on'], 'required' => $field['required'], 'choices' => $choices,
                        ];
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * The choices a pick list can take from another field: typed choices, or the list an engine block holds.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, list<string>> `card key|field key` => choices
     */
    private static function choiceSources(array $snapshot): array
    {
        $engineData = [];

        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                $engineData[$block['type']] ??= $block['data'];
            }
        }

        $sources = [];

        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] !== BlueprintBlock::TYPE) {
                    continue;
                }

                $component = $block['data']['component'] ?? null;
                $built = ComponentCatalogue::engineFields($component);
                $engineBlock = ComponentCatalogue::find($component)['block'] ?? '';

                foreach ($block['data']['fields'] as $field) {
                    $sync = $built[$field['engine'] ?? '']['sync'] ?? null;
                    $held = $sync === null ? null : ($engineData[$engineBlock][$sync] ?? null);
                    $sources[$block['key'].'|'.$field['key']] = $field['type'] === CheckoutFieldType::Choice->value ? array_values(is_array($held) ? $held : $field['choices']) : [];
                }
            }
        }

        return $sources;
    }

    /**
     * The client permission ceiling in a stored snapshot: the first Access ceiling block's
     * permissions, or none.
     *
     * @param  array<mixed>  $snapshot
     * @return list<string>
     */
    public static function ceiling(array $snapshot): array
    {
        foreach ((array) ($snapshot['parts'] ?? []) as $blocks) {
            foreach ((array) $blocks as $block) {
                if (($block['type'] ?? null) === 'access_ceiling') {
                    return array_values(array_filter((array) ($block['data']['permissions'] ?? []), 'is_string'));
                }
            }
        }

        return [];
    }

    /**
     * Who the contract's people contact for help, shown in the shop's footer: the contract's
     * own help block, or null if it has none.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{email: string|null, phone: string|null, hours: string|null, note: string|null}|null
     */
    public static function helpContact(array $snapshot): ?array
    {
        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === self::HELP_BLOCK) {
                    return $block['data'];
                }
            }
        }

        return null;
    }

    /** Plain text: no control characters, trimmed. */
    public static function plain(mixed $value): string
    {
        return trim((string) preg_replace('/\p{Cc}/u', '', is_scalar($value) ? (string) $value : ''));
    }

    /**
     * @param  array<string, true>  $keys  keys already used in this snapshot
     * @return Block
     */
    private static function block(string $part, mixed $block, array &$keys): array
    {
        if (! is_array($block) || ! is_string($block['type'] ?? null) || preg_match('/^[a-z_]{1,60}$/', $block['type']) !== 1 || ! is_array($block['data'] ?? [])) {
            throw new ContractRulesRefused('A block in this contract is not set up correctly.');
        }

        $type = $block['type'];
        $data = $block['data'] ?? [];

        $data = match ($type) {
            self::DELIVERY_BLOCK => $part === 'delivery' ? self::delivery($data) : throw new ContractRulesRefused('The delivery rule belongs in the Delivery part.'),
            self::CUSTOM_FIELDS_BLOCK => ['fields' => self::fields($data['fields'] ?? [], $keys)],
            BlueprintBlock::TYPE => self::blueprintBlock($data, $keys),
            self::HELP_BLOCK => self::help($data),
            default => $data,
        };

        return ['type' => $type, 'key' => self::key($block['key'] ?? null, $keys), 'data' => $data];
    }

    /**
     * Strict: the block's own keys only, each field in its type's shape.
     *
     * @param  array<mixed>  $data
     * @param  array<string, true>  $keys
     * @return array<string, mixed>
     */
    private static function blueprintBlock(array $data, array &$keys): array
    {
        $refusal = 'A blueprint block in this contract is not set up correctly.';
        $icon = $data['icon'] ?? null;

        if (array_diff(array_keys($data), ['name', 'icon', 'source', 'component', 'fields', 'values']) !== [] || ! in_array($icon, BlueprintBlock::ICONS, true)) {
            throw new ContractRulesRefused($refusal);
        }

        $tidy = ['name' => self::label($data['name'] ?? null, 'Give every blueprint block a name of up to '.self::MAX_LABEL_LENGTH.' characters.'), 'icon' => $icon];

        if (($data['source'] ?? null) !== null) {
            $source = $data['source'];

            if (! is_array($source) || array_diff(array_keys($source), ['library_block_id', 'version']) !== [] || count($source) !== 2
                || filter_var($source['library_block_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
                || filter_var($source['version'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new ContractRulesRefused($refusal);
            }

            $tidy['source'] = ['library_block_id' => (int) $source['library_block_id'], 'version' => (int) $source['version']];
        }

        if (($data['component'] ?? null) !== null) {
            if (! is_string($data['component']) || ! in_array($data['component'], ComponentCatalogue::placeableKeys(), true)) {
                throw new ContractRulesRefused($refusal);
            }

            $tidy['component'] = $data['component'];
        }

        $tidy['fields'] = array_map(fn (mixed $field): array => self::blueprintField($field, $keys, isset($tidy['component']), $tidy['component'] ?? null), self::list($data['fields'] ?? null));

        if (isset($data['values'])) {
            $values = is_array($data['values']) ? FieldValues::clean($tidy['fields'], $data['values'], strict: false) : throw new ContractRulesRefused($refusal);

            if ($values !== []) {
                $tidy['values'] = $values;
            }
        }

        return $tidy;
    }

    /**
     * One field, strictly: its type's own settings only, and its answers (`from`, `vary_by`) in their one shape.
     *
     * @param  array<string, true>  $keys
     * @return array<string, mixed>
     */
    private static function blueprintField(mixed $field, array &$keys, bool $onComponent, ?string $component = null): array
    {
        if (! is_array($field)) {
            throw new ContractRulesRefused('A field in this contract is not set up correctly.');
        }

        $label = self::label($field['label'] ?? null, 'Give every field a label of up to '.self::MAX_LABEL_LENGTH.' characters.');
        $type = (string) ($field['type'] ?? '');

        if (array_diff(array_keys($field), ['key', 'label', 'type', 'required', 'filled_by', 'shows_on', 'choices', 'unit', 'engine', 'own', 'hidden', 'tip', 'from', 'vary_by', 'settings', 'unique', 'private']) !== []) {
            throw new ContractRulesRefused("The field “{$label}” has a setting the portal doesn’t know.");
        }

        $engine = $field['engine'] ?? null;

        if ($engine !== null && (! $onComponent || ! is_string($engine) || preg_match('/^[a-z_]{1,40}$/', $engine) !== 1)) {
            throw new ContractRulesRefused("The field “{$label}” has a setting the portal doesn’t know.");
        }

        $from = $field['from'] ?? null;
        $vary = $field['vary_by'] ?? null;

        if (($from !== null && $type !== CheckoutFieldType::Choice->value)
            || ($vary !== null && ! in_array($type, [CheckoutFieldType::Number->value, CheckoutFieldType::YesNo->value], true))) {
            throw new ContractRulesRefused("The field “{$label}” has an answer its type can’t have.");
        }

        // A built-in pick list, or one that takes its choices from another field, holds none of its own.
        $tidy = self::field($field, $keys, $engine !== null || $from !== null, blueprint: true);
        $extra = FieldSettings::tidy($type, $field);

        try {
            FieldSettings::check($field);
        } catch (ContractRulesRefused) {
            throw new ContractRulesRefused("The field “{$label}” has a setting its type can’t have.");
        }

        if (($field['settings'] ?? null) !== ($extra['settings'] ?? null)) {
            throw new ContractRulesRefused("The field “{$label}” has a setting the portal doesn’t know.");
        }

        $tidy = [...$tidy, ...$extra];

        if (($field['unit'] ?? null) !== null) {
            if ($field['unit'] !== BlueprintBlock::MONEY_UNIT || $type !== CheckoutFieldType::Number->value) {
                throw new ContractRulesRefused("The field “{$label}” can only use cents as a unit, and only as a number.");
            }

            $tidy['unit'] = BlueprintBlock::MONEY_UNIT;
        }

        if ($engine !== null) {
            $tidy['engine'] = $engine;
        }

        if (($field['own'] ?? false) === true) {
            $tidy['own'] = true;
        }

        if (($field['hidden'] ?? null) !== null && ($field['hidden'] !== true || $engine === null || ! BuiltInFields::hideable($component, $engine))) {
            throw new ContractRulesRefused("The field “{$label}” has a setting the portal doesn’t know.");
        }

        if (($field['tip'] ?? null) !== null && (! is_string($field['tip']) || $engine === null || mb_strlen($field['tip']) > BuiltInFields::TIP_MAX)) {
            throw new ContractRulesRefused("The field “{$label}” has a setting the portal doesn’t know.");
        }

        $tidy = [...$tidy, ...BuiltInFields::tidy($field)];

        if ($from !== null) {
            $tidy['from'] = self::target($from, ['block', 'field'], $label);
        }

        if ($vary !== null) {
            $tidy['vary_by'] = is_array($vary) && array_keys($vary) === ['set_in'] && $vary['set_in'] === ComponentCatalogue::SET_IN
                ? ['set_in' => ComponentCatalogue::SET_IN]
                : self::target($vary, ['block', 'field'], $label);
        }

        return $tidy;
    }

    /**
     * An answer's target: exactly these keys, each a key the server issued.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private static function target(mixed $target, array $names, string $label): array
    {
        if (! is_array($target) || array_keys($target) !== $names) {
            throw new ContractRulesRefused("The answer for “{$label}” needs a component and a field.");
        }

        foreach ($target as $value) {
            if (! is_string($value) || preg_match(BlueprintBlock::KEY_PATTERN, $value) !== 1) {
                throw new ContractRulesRefused("The answer for “{$label}” needs a component and a field.");
            }
        }

        return $target;
    }

    /**
     * @param  array<mixed>  $data
     * @return array{email: string|null, phone: string|null, hours: string|null, note: string|null}
     */
    private static function help(array $data): array
    {
        $email = self::plain($data['email'] ?? '');
        $phone = self::plain($data['phone'] ?? '');
        $hours = self::plain($data['hours'] ?? '');
        $note = self::plain($data['note'] ?? '');

        if (($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 120))
            || ($phone !== '' && preg_match('/^[0-9 +()-]{6,20}$/', $phone) !== 1)
            || mb_strlen($hours) > 100 || mb_strlen($note) > 300 || ($email === '' && $phone === '')) {
            throw new ContractRulesRefused('The help contact needs an email address or a phone number, written correctly.');
        }

        return ['email' => $email === '' ? null : $email, 'phone' => $phone === '' ? null : $phone, 'hours' => $hours === '' ? null : $hours, 'note' => $note === '' ? null : $note];
    }

    /**
     * @param  array<mixed>  $data
     * @return array{destinations: list<string>}
     */
    private static function delivery(array $data): array
    {
        $given = self::list($data['destinations'] ?? []);
        $destinations = array_map(fn (mixed $value): ?DeliveryDestination => is_string($value) ? DeliveryDestination::tryFrom($value) : null, $given);

        if ($destinations === [] || in_array(null, $destinations, true) || count(array_unique($given, SORT_REGULAR)) !== count($given)) {
            throw new ContractRulesRefused('Choose at least one place orders can go, each once.');
        }

        return ['destinations' => array_map(fn (DeliveryDestination $destination): string => $destination->value, $destinations)];
    }

    /**
     * @param  array<string, true>  $keys
     * @return list<Field>
     */
    private static function fields(mixed $given, array &$keys): array
    {
        $fields = [];

        foreach (self::list($given) as $field) {
            $fields[] = self::field($field, $keys);
        }

        return $fields;
    }

    /**
     * @param  array<string, true>  $keys
     * @param  bool  $choicesElsewhere  a pick list whose choices an engine block or another field holds
     * @return Field
     */
    private static function field(mixed $field, array &$keys, bool $choicesElsewhere = false, bool $blueprint = false): array
    {
        if (! is_array($field)) {
            throw new ContractRulesRefused('A field in this contract is not set up correctly.');
        }

        $label = self::label($field['label'] ?? null, 'Give every field a label of up to '.self::MAX_LABEL_LENGTH.' characters.');
        $type = $blueprint
            ? (in_array($field['type'] ?? null, FieldSettings::TYPES, true) ? (string) $field['type'] : null)
            : CheckoutFieldType::tryFrom((string) ($field['type'] ?? ''))?->value;
        $filledBy = FieldFilledBy::tryFrom((string) ($field['filled_by'] ?? ''));
        $showsOn = array_map(fn (mixed $place): ?FieldShowsOn => is_string($place) ? FieldShowsOn::tryFrom($place) : null, self::list($field['shows_on'] ?? []));

        if ($type === null || $filledBy === null || in_array(null, $showsOn, true)) {
            throw new ContractRulesRefused("The field “{$label}” needs a type, who fills it in and where it shows.");
        }

        $choices = [];

        if ($type === CheckoutFieldType::Choice->value) {
            $choices = array_map(fn (mixed $choice): string => self::label($choice, "Each choice in “{$label}” needs a label of up to ".self::MAX_LABEL_LENGTH.' characters.'), self::list($field['choices'] ?? []));

            if (($choices === [] && ! $choicesElsewhere) || count($choices) > self::MAX_CHOICES || count(array_unique($choices)) !== count($choices)) {
                throw new ContractRulesRefused("The field “{$label}” needs between 1 and ".self::MAX_CHOICES.' different choices.');
            }
        }

        return [
            'key' => self::key($field['key'] ?? null, $keys),
            'label' => $label,
            'type' => $type,
            'filled_by' => $filledBy->value,
            'shows_on' => array_values(array_unique(array_map(fn (FieldShowsOn $place): string => $place->value, $showsOn))),
            'required' => filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'choices' => $choices,
        ];
    }

    /** @param  list<Block>  $blocks */
    private static function assertFieldLimit(array $blocks): void
    {
        $count = 0;

        foreach ($blocks as $block) {
            $count += in_array($block['type'], [self::CUSTOM_FIELDS_BLOCK, BlueprintBlock::TYPE], true) ? count($block['data']['fields']) : 0;
        }

        if ($count > self::MAX_FIELDS_PER_PART) {
            throw new ContractRulesRefused('A part can hold at most '.self::MAX_FIELDS_PER_PART.' of your own fields.');
        }
    }

    /**
     * @param  array<mixed>  $given
     * @return array<string, int>
     */
    private static function windows(array $given): array
    {
        $windows = [];

        foreach (self::WINDOWS as $name => [$default, $min, $max]) {
            $value = $given[$name] ?? $default;

            if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
                throw new ContractRulesRefused("Each time window must be a whole number between {$min} and {$max}.");
            }

            $windows[$name] = (int) $value;
        }

        return $windows;
    }

    /** @param  array<string, true>  $keys */
    private static function key(mixed $given, array &$keys): string
    {
        $key = is_string($given) && $given !== '' ? $given : (string) Str::ulid();

        if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $key) !== 1 || isset($keys[$key])) {
            throw new ContractRulesRefused('Each block and field needs its own key.');
        }

        $keys[$key] = true;

        return $key;
    }

    private static function label(mixed $value, string $refusal): string
    {
        $label = self::plain($value);

        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new ContractRulesRefused($refusal);
        }

        return $label;
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ContractRulesRefused('A setting in this contract is not set up correctly.');
        }

        return $value;
    }
}
