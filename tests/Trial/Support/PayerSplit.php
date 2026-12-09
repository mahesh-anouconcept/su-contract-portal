<?php

namespace Tests\Trial\Support;

use InvalidArgumentException;

final class PayerSplit
{
    /**
     * @param  array<string, int>  $amounts  Server-calculated cents by SKU in cart order.
     * @param  list<string>  $coveredSkus  Employer-funded SKUs from contract rules.
     * @return array{lines: array<string, array{employer: int, card: int}>, employer: int, card: int}
     */
    public function allocate(array $amounts, array $coveredSkus, int $allowance): array
    {
        if ($allowance < 0) {
            throw new InvalidArgumentException('Allowance must be non-negative.');
        }

        $lines = [];
        $employer = 0;
        $card = 0;

        foreach ($amounts as $sku => $cents) {
            if ($cents < 0) {
                throw new InvalidArgumentException('Line totals must be non-negative.');
            }

            $covered = in_array($sku, $coveredSkus, true) ? min($cents, $allowance - $employer) : 0;
            $lines[$sku] = ['employer' => $covered, 'card' => $cents - $covered];
            $employer += $covered;
            $card += $cents - $covered;
        }

        return ['lines' => $lines, 'employer' => $employer, 'card' => $card];
    }
}
