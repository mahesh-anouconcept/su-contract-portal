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

    /**
     * The type pills of the "Add a field" window (Structure and Details), as the person sees them: key => [name, its (i)]. "Your own choices" and
     * "From a list" are the two kinds of pick list. The Type column and Details read the same names (typeName).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const TYPE_PILLS = [
        'text' => ['Text', 'A short line of text.'],
        'number' => ['Number', 'A whole or decimal number.'],
        'money' => ['Money', 'A dollar amount.'],
        'date' => ['Date', 'A date.'],
        'yes_no' => ['Yes or no', 'A tick box.'],
        'choice' => [self::OWN_CHOICES, 'Type the choices yourself.'],
        'from' => [self::FROM_LIST, 'Picks from departments, job titles, sites…'],
        'file' => ['File', 'A document or an image.'],
    ];

    public const OWN_CHOICES = 'Your own choices';

    public const FROM_LIST = 'From a list';

    /** @var array<string, array{0: string, 1: string}> "What is it about?": key => [name, its (i)] */
    public const ABOUT = [
        'person' => ['Each person', 'Asked for every person on the contract. It is kept in Staff details unless you pick another field group.'],
        'site' => ['Each branch or site', 'Asked for every branch or site. It is kept in Sites unless you pick another field group.'],
        'order' => ['Each order', 'Asked on every order, so the person ordering fills it in at checkout.'],
        'contract' => ['The contract', 'Asked once for the whole contract, in the field group you pick.'],
    ];

    /** @var array{0: string, 1: string} not built yet: shown disabled with its (i) */
    public const ABOUT_LATER = ['Each product', 'Coming later: a field asked for each product.'];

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
