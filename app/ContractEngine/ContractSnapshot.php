<?php

namespace App\ContractEngine;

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
     * Every custom field in the contract, in part and block order.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<Field>
     */
    public static function customFields(array $snapshot): array
    {
        $fields = [];

        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === self::CUSTOM_FIELDS_BLOCK) {
                    array_push($fields, ...$block['data']['fields']);
                }
            }
        }

        return $fields;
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
     * @return array{email: string|null, phone: string|null, hours: string|null, note: string|null, use_business_details?: bool}|null
     */
    public static function helpContact(array $snapshot): ?array
    {
        foreach ($snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === self::HELP_BLOCK) {
                    // "Use Southern Uniforms' details" is on: the contract holds no contact of its own.
                    return ($block['data']['use_business_details'] ?? false) === true ? null : $block['data'];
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
            self::HELP_BLOCK => self::help($data),
            default => $data,
        };

        return ['type' => $type, 'key' => self::key($block['key'] ?? null, $keys), 'data' => $data];
    }

    /**
     * A help block saved before the "use Southern Uniforms' details" switch has no such key: it holds its own
     * contact, so it reads as "off" and keeps the email-or-phone rule.
     *
     * @param  array<mixed>  $data
     * @return array{email: string|null, phone: string|null, hours: string|null, note: string|null, use_business_details: bool}
     */
    private static function help(array $data): array
    {
        $email = self::plain($data['email'] ?? '');
        $phone = self::plain($data['phone'] ?? '');
        $hours = self::plain($data['hours'] ?? '');
        $note = self::plain($data['note'] ?? '');
        $business = ($data['use_business_details'] ?? false) === true;

        if (($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 120))
            || ($phone !== '' && preg_match('/^[0-9 +()-]{6,20}$/', $phone) !== 1)
            || mb_strlen($hours) > 100 || mb_strlen($note) > 300 || (! $business && $email === '' && $phone === '')) {
            throw new ContractRulesRefused('The help contact needs an email address or a phone number, written correctly.');
        }

        return ['email' => $email === '' ? null : $email, 'phone' => $phone === '' ? null : $phone, 'hours' => $hours === '' ? null : $hours, 'note' => $note === '' ? null : $note, 'use_business_details' => $business];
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
     * @return Field
     */
    private static function field(mixed $field, array &$keys): array
    {
        if (! is_array($field)) {
            throw new ContractRulesRefused('A field in this contract is not set up correctly.');
        }

        $label = self::label($field['label'] ?? null, 'Give every field a label of up to '.self::MAX_LABEL_LENGTH.' characters.');
        $type = CheckoutFieldType::tryFrom((string) ($field['type'] ?? ''));
        $filledBy = FieldFilledBy::tryFrom((string) ($field['filled_by'] ?? ''));
        $showsOn = array_map(fn (mixed $place): ?FieldShowsOn => is_string($place) ? FieldShowsOn::tryFrom($place) : null, self::list($field['shows_on'] ?? []));

        if ($type === null || $filledBy === null || in_array(null, $showsOn, true)) {
            throw new ContractRulesRefused("The field “{$label}” needs a type, who fills it in and where it shows.");
        }

        $choices = [];

        if ($type === CheckoutFieldType::Choice) {
            $choices = array_map(fn (mixed $choice): string => self::label($choice, "Each choice in “{$label}” needs a label of up to ".self::MAX_LABEL_LENGTH.' characters.'), self::list($field['choices'] ?? []));

            if ($choices === [] || count($choices) > self::MAX_CHOICES || count(array_unique($choices)) !== count($choices)) {
                throw new ContractRulesRefused("The field “{$label}” needs between 1 and ".self::MAX_CHOICES.' different choices.');
            }
        }

        return [
            'key' => self::key($field['key'] ?? null, $keys),
            'label' => $label,
            'type' => $type->value,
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
            $count += $block['type'] === self::CUSTOM_FIELDS_BLOCK ? count($block['data']['fields']) : 0;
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
