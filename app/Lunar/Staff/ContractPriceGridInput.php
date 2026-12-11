<?php

namespace App\Lunar\Staff;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ContractPriceGridInput
{
    public const PRICE_RULE = 'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/';

    public const ADJUSTMENT_PATTERN = '/\A[+-]?[0-9]{1,6}(?:\.[0-9]{1,4})?\z/';

    public static function price(mixed $value): int
    {
        Validator::make(['price' => $value], ['price' => ['required', 'string', self::PRICE_RULE]], [
            'price.regex' => 'Enter an AUD price with up to two decimal places.',
        ])->validate();

        return self::checkPrice(Cents::fromDollars((string) $value));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{unit: string, amount: int}
     */
    public static function adjustment(array $input): array
    {
        $valid = Validator::make($input, [
            'unit' => ['required', Rule::in(['percent', 'dollars'])],
            'amount' => ['required', 'string', 'regex:'.self::ADJUSTMENT_PATTERN],
        ])->validate();
        $typed = (string) $valid['amount'];
        [$whole, $fraction] = array_pad(explode('.', ltrim($typed, '+-'), 2), 2, '');
        $amount = (int) $whole * 10_000 + (int) str_pad($fraction, 4, '0');

        return ['unit' => (string) $valid['unit'], 'amount' => str_starts_with($typed, '-') ? -$amount : $amount];
    }

    /** @param array{unit: string, amount: int} $adjustment */
    public static function adjustedPrice(?int $price, array $adjustment): int
    {
        if ($price === null) {
            throw ValidationException::withMessages(['price' => 'Enter a contract price for each selected variant before using a bulk adjustment.']);
        }

        $price = self::checkPrice($price);
        $amount = $adjustment['amount'];

        // Inputs have four decimal places. Keep the fractional cent until rounding the result.
        $cents = $adjustment['unit'] === 'dollars'
            ? intdiv($price * 100 + $amount + 50, 100)
            : intdiv($price * (1_000_000 + $amount) + 500_000, 1_000_000);

        return self::checkPrice($cents);
    }

    private static function checkPrice(int $cents): int
    {
        if ($cents < 1 || $cents > ContractCatalogueWrites::MAX_PRICE_CENTS) {
            throw ValidationException::withMessages(['price' => 'Each contract price must be between $0.01 and $999,999.99.']);
        }

        return $cents;
    }
}
