<?php

namespace App\ContractEngine\Components;

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\ContractRulesRefused;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use SensitiveParameter;

/**
 * The one-time authenticator code for each structural action (owner decision Q-03, 18/12/2026): adding, renaming, deleting or reordering
 * a field or a field group, and turning one on or off. The code is for that one action only. There is no session unlock and no
 * whole-group unlock. It reuses the step-up that restore and contract deletion use (App\Auth\StepUp): the code is checked against the
 * signed-in person's own secret, can never be used twice and is throttled.
 */
final class StructureCode
{
    public const ACTION = 'change-structure';

    public const WRONG = 'That code was not accepted. Enter the current 6-digit code from your authenticator app. A code works once.';

    public function __construct(private readonly StepUp $stepUp) {}

    /** The step-up target: one contract's structure, or the shared library's. */
    public static function target(?int $contractId): string
    {
        return $contractId === null ? 'structure:library' : "structure:{$contractId}";
    }

    /**
     * Step 1 of a structural change: checks the code now, so a wrong one is refused before any form opens. The code is not spent yet. The
     * right to make one change is held for this person, this session and this contract (5 minutes) and is spent once by spend().
     *
     * @throws ContractRulesRefused
     */
    public function verify(?int $contractId, #[SensitiveParameter] ?string $code): void
    {
        if (blank($code)) {
            throw new ContractRulesRefused('Enter the 6-digit code from your authenticator app.');
        }

        try {
            $granted = $this->stepUp->confirm(StaffRoles::GUARD, self::ACTION, self::target($contractId), (string) $code);
        } catch (ThrottleRequestsException) {
            throw new ContractRulesRefused('Too many wrong codes. Wait a few minutes and try again.');
        }

        if (! $granted) {
            throw new ContractRulesRefused(self::WRONG);
        }
    }

    /** Throws away a verified code that was not used (the person cancelled after step 1). */
    public function release(?int $contractId): void
    {
        $this->stepUp->consume(StaffRoles::GUARD, self::ACTION, self::target($contractId));
    }

    /**
     * Spends the code for one change. With a code, it is checked here (the one-step way). With none, the change spends what verify() granted:
     * a grant works once. Call it last, after every other rule has said yes, so a refusal does not use a code up.
     *
     * @throws ContractRulesRefused
     */
    public function spend(?int $contractId, #[SensitiveParameter] ?string $code): void
    {
        try {
            $granted = blank($code)
                ? $this->stepUp->consume(StaffRoles::GUARD, self::ACTION, self::target($contractId))
                : $this->stepUp->confirm(StaffRoles::GUARD, self::ACTION, self::target($contractId), (string) $code)
                    && $this->stepUp->consume(StaffRoles::GUARD, self::ACTION, self::target($contractId));
        } catch (ThrottleRequestsException) {
            throw new ContractRulesRefused('Too many wrong codes. Wait a few minutes and try again.');
        }

        if (! $granted) {
            throw new ContractRulesRefused(blank($code) ? 'Enter a code from your authenticator app to make this change.' : self::WRONG);
        }
    }
}
