<?php

namespace App\ContractEngine;

use App\Auth\StepUp;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;
use SensitiveParameter;

/**
 * Who may change a contract's blueprint. Every write that touches it (ContractParts::save() with blueprint entries, saveMany(),
 * CanvasLayout::move() and the library's add and save back) needs both:
 * - the `Edit:ContractBlueprint` permission, which only a super admin can give (re-read from the database on every write), on top of
 *   Update contracts; and
 * - a live editing grant: a fresh one-time code once per editing session, reusable for 15 minutes, for this contract only, bound to
 *   the session, guard, principal and contract (StepUp, action `blueprint.edit`). It is never extended. The grant and each refusal are audited.
 */
final class BlueprintEditing
{
    public const PERMISSION = 'Edit:ContractBlueprint';

    public const ACTION = 'blueprint.edit';

    public const GUARD = 'staff';

    public function __construct(private readonly StepUp $stepUp, private readonly ContractContext $context) {}

    /**
     * "Edit blueprint": checks a fresh code and opens a 15-minute editing session for the current contract.
     *
     * @throws AuthorizationException
     */
    public function unlock(Staff $by, #[SensitiveParameter] string $code): bool
    {
        StaffActor::require($by, self::PERMISSION);

        return $this->stepUp->confirm(self::GUARD, self::ACTION, $this->context->id(), $code, StepUp::REUSABLE_SECONDS);
    }

    public function isUnlocked(): bool
    {
        return $this->context->has() && $this->stepUp->holds(self::GUARD, self::ACTION, $this->context->id());
    }

    /**
     * Refuses the write unless the person holds the permission and a live grant for this contract.
     *
     * @throws AuthorizationException
     * @throws ContractRulesRefused
     */
    public function require(Staff $by): void
    {
        StaffActor::require($by, self::PERMISSION);

        if (! $this->isUnlocked()) {
            $this->stepUp->recordRefusal(self::GUARD, self::ACTION, $this->context->has() ? $this->context->id() : null);

            throw new ContractRulesRefused('Editing the blueprint is locked. Enter a one-time code from your authenticator app to unlock it.');
        }
    }
}
