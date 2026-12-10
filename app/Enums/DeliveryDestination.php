<?php

namespace App\Enums;

/** Where a contract lets an order go (the Delivery block). */
enum DeliveryDestination: string
{
    /** The address of the person's branch or site (the nearest account up their tree that has one). */
    case Branch = 'branch';

    /** The address of the sub-agent the person sits under. */
    case SubAgent = 'sub_agent';

    /** The person's own address (12D). Off unless the contract turns it on. */
    case Person = 'person';

    public function label(): string
    {
        return match ($this) {
            self::Branch => 'The person’s branch or site',
            self::SubAgent => 'The sub-agent’s own address',
            self::Person => 'The person’s own address (home delivery)',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
