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

    /**
     * A hash of what the person is shown: the totals and, per line, the item, quantity, price, GST, who pays and
     * the allowance group. Checkout::place works the same hash out again and refuses if it changed since.
     */
    public function fingerprint(): string
    {
        return self::fingerprintOf($this->lines, $this->totals);
    }

    /**
     * @param  list<PlannedLine>  $lines
     * @param  array{employer_cents: int, card_cents: int, gst_cents: int}  $totals
     */
    public static function fingerprintOf(array $lines, array $totals): string
    {
        $rows = array_map(fn (PlannedLine $line): array => [
            $line->type, $line->productId, $line->variantId, $line->quantity, $line->payer->value,
            $line->allowanceGroupId, $line->unitCents, $line->unitGstCents, $line->overLimit,
        ], $lines);

        return hash_hmac('sha256', json_encode([$totals, $rows], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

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
