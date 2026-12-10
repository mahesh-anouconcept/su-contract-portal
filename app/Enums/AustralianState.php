<?php

namespace App\Enums;

/** Australian states and territories, with the postcode ranges Australia Post uses for each. */
enum AustralianState: string
{
    case Act = 'ACT';
    case Nsw = 'NSW';
    case Nt = 'NT';
    case Qld = 'QLD';
    case Sa = 'SA';
    case Tas = 'TAS';
    case Vic = 'VIC';
    case Wa = 'WA';

    private const POSTCODES = [
        'ACT' => [[200, 299], [2600, 2618], [2900, 2920]],
        'NSW' => [[1000, 2599], [2619, 2899], [2921, 2999]],
        'NT' => [[800, 999]],
        'QLD' => [[4000, 4999], [9000, 9999]],
        'SA' => [[5000, 5999]],
        'TAS' => [[7000, 7999]],
        'VIC' => [[3000, 3999], [8000, 8999]],
        'WA' => [[6000, 6999]],
    ];

    public function label(): string
    {
        return match ($this) {
            self::Act => 'Australian Capital Territory',
            self::Nsw => 'New South Wales',
            self::Nt => 'Northern Territory',
            self::Qld => 'Queensland',
            self::Sa => 'South Australia',
            self::Tas => 'Tasmania',
            self::Vic => 'Victoria',
            self::Wa => 'Western Australia',
        };
    }

    /** Is this four-digit postcode in this state's ranges? */
    public function hasPostcode(string $postcode): bool
    {
        if (preg_match('/^\d{4}$/', $postcode) !== 1) {
            return false;
        }

        foreach (self::POSTCODES[$this->value] as [$from, $to]) {
            if ((int) $postcode >= $from && (int) $postcode <= $to) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $state): array => [$state->value, $state->value], self::cases()), 1, 0);
    }
}
