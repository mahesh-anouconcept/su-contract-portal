<?php

namespace App\Allowances;

use App\ContractEngine\ContractVersions;
use App\Models\ContractVersion;
use Carbon\CarbonImmutable;

/**
 * When allowance periods reset and how long they last: the one source is the `allowance` block of
 * the contract version in force (the builder's "Yearly allowance per person" block). A contract
 * with no such block, or no live version yet, uses the defaults: each person's start-date
 * anniversary and 12 months. Periods follow the live version; the cover window follows the order's
 * own pinned version instead (see Allowances::cover).
 */
final readonly class AllowanceTerms
{
    public const ANNIVERSARY = 'anniversary';

    public const FIXED_DATE = 'fixed_date';

    /** `period_months` of an allowance that never resets: one allowance for the whole contract. */
    public const NO_RESET = 0;

    public const PERIODS = [self::NO_RESET, 6, 12, 18, 24, 36];

    public const BLOCK = 'allowance';

    public function __construct(
        public string $resetBasis = self::ANNIVERSARY,
        public ?CarbonImmutable $anchorDate = null,
        public int $periodMonths = 12,
    ) {}

    /** Does the allowance never reset (once, for the whole contract)? */
    public function neverResets(): bool
    {
        return $this->periodMonths === self::NO_RESET;
    }

    /** The current contract's terms, from its live version. */
    public static function live(): self
    {
        return self::of(app(ContractVersions::class)->live());
    }

    /** @throws AllowanceRefused when the stored block is not one the portal knows (it never guesses) */
    public static function of(?ContractVersion $version): self
    {
        $data = null;

        foreach ($version?->snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === self::BLOCK) {
                    $data = $block['data'];
                }
            }
        }

        if ($data === null) {
            return new self;
        }

        $basis = $data['reset_basis'] ?? null;
        $months = $data['period_months'] ?? null;
        $date = $data['fixed_reset_date'] ?? null;

        if ($months === self::NO_RESET) {
            return new self(self::ANNIVERSARY, null, self::NO_RESET); // nothing resets, so there is no reset basis or date to read
        }

        if (! in_array($basis, [self::ANNIVERSARY, self::FIXED_DATE], true) || ! in_array($months, self::PERIODS, true)) {
            throw new AllowanceRefused('The allowance period setting in this contract is not set up correctly.');
        }

        if ($basis === self::FIXED_DATE && (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1)) {
            throw new AllowanceRefused('The allowance reset date in this contract is not set up correctly.');
        }

        return new self($basis, $basis === self::FIXED_DATE ? Periods::date($date) : null, $months);
    }
}
