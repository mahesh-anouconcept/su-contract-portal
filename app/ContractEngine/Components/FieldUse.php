<?php

namespace App\ContractEngine\Components;

use App\Enums\FieldShowsOn;

/**
 * What a field people added does, in the words of the "Add a field" window and of the field's (i) on Details: kept on record, asked on the
 * order form, printed on the invoice or printed on the delivery label. One place for the keys, the words and the `shows_on` each key sets.
 */
final class FieldUse
{
    public const RECORD = 'record';

    public const ORDER_FORM = 'order_form';

    public const INVOICE = 'invoice';

    public const LABEL = 'label';

    /** @var array<string, string> key => what the field's (i) and the window's "Where it is used" line say */
    public const LINES = [
        self::RECORD => 'Kept on record: nothing else uses it yet.',
        self::ORDER_FORM => 'Asked on the order form.',
        self::INVOICE => 'Printed on the invoice.',
        self::LABEL => 'Printed on the delivery label.',
    ];

    /** @var array<string, string> key => the pill's name */
    public const NAMES = [
        self::RECORD => 'Kept on record',
        self::ORDER_FORM => 'Asked on the order form',
        self::INVOICE => 'Printed on the invoice',
        self::LABEL => 'Printed on the delivery label',
    ];

    /** The `shows_on` each key sets on a field. */
    public const SHOWS_ON = [
        self::RECORD => [],
        self::ORDER_FORM => [FieldShowsOn::OrderForm->value],
        self::INVOICE => [FieldShowsOn::Invoice->value],
        self::LABEL => [FieldShowsOn::PackingSlip->value],
    ];

    /** The behaviours the engine cannot do yet: shown as disabled "Coming later" pills. */
    public const LATER = ['Only for certain products', 'Needs approval above a value'];

    /**
     * The (i) of an added field: where its value is used.
     *
     * @param  array<string, mixed>  $field
     */
    public static function line(array $field): string
    {
        $shows = (array) ($field['shows_on'] ?? []);

        foreach (self::SHOWS_ON as $key => $on) {
            if ($on !== [] && in_array($on[0], $shows, true)) {
                return self::LINES[$key];
            }
        }

        return self::LINES[self::RECORD];
    }
}
