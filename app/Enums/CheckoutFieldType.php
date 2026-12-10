<?php

namespace App\Enums;

/** The kinds of value a contract's own field (custom fields block) can hold. */
enum CheckoutFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Choice = 'choice';
    case YesNo = 'yes_no';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Text',
            self::Number => 'Number',
            self::Date => 'Date',
            self::Choice => 'List of choices',
            self::YesNo => 'Yes or no',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
