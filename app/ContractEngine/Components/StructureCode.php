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
     * Checks the code and spends it. Call it last, after every other rule has said yes, so a refusal does not use a code up.
     *
     * @throws ContractRulesRefused
     */
    public function spend(?int $contractId, #[SensitiveParameter] ?string $code): void
    {
        if (blank($code)) {
            throw new ContractRulesRefused('Enter a code from your authenticator app to make this change.');
        }

        try {
            $granted = $this->stepUp->confirm(StaffRoles::GUARD, self::ACTION, self::target($contractId), (string) $code)
                && $this->stepUp->consume(StaffRoles::GUARD, self::ACTION, self::target($contractId));
        } catch (ThrottleRequestsException) {
            throw new ContractRulesRefused('Too many wrong codes. Wait a few minutes and try again.');
        }

        if (! $granted) {
            throw new ContractRulesRefused(self::WRONG);
        }
    }
}
