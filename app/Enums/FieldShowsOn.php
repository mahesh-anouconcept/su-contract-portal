<?php

namespace App\Enums;

/** Where a contract's own field and its value are shown. */
enum FieldShowsOn: string
{
    case OrderForm = 'order_form';
    case Invoice = 'invoice';
    case PackingSlip = 'packing_slip';

    public function label(): string
    {
        return match ($this) {
            self::OrderForm => 'Order page',
            self::Invoice => 'Invoice',
            self::PackingSlip => 'Packing slip',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
