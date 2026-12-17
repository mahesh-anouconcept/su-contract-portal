<?php

namespace App\Enums;

use App\ContractEngine\Guided\SetupChoices;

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
        return SetupChoices::DELIVERY[$this->value];
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
