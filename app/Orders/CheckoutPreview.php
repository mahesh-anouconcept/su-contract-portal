<?php

namespace App\Orders;

use App\ContractEngine\DeliveryChoice;

/**
 * What the checkout page shows before the person places the order: how each line is paid, the
 * totals in cents, the delivery choices and the contract's own fields. All of it is worked out on
 * the server and only for display: placing the order works it all out again.
 *
 * @phpstan-import-type Field from \App\ContractEngine\ContractSnapshot
 */
final readonly class CheckoutPreview
{
    /**
     * @param  list<PlannedLine>  $lines
     * @param  array{employer_cents: int, card_cents: int, gst_cents: int}  $totals
     * @param  list<DeliveryChoice>  $choices
     * @param  list<Field>  $fields
     */
    public function __construct(
        public array $lines,
        public array $totals,
        public array $choices,
        public array $fields,
        public ?string $approvalNote,
    ) {}

    /** True when the wearer has no address and the form to add one should show. */
    public function needsAddress(): bool
    {
        foreach ($this->choices as $choice) {
            if ($choice->needsAddress) {
                return true;
            }
        }

        return false;
    }
}
