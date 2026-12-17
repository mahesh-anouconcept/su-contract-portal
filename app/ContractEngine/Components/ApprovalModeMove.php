<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ContractPartName;
use Lunar\Admin\Models\Staff;

/**
 * An approval mode that is no longer a choice for the contract's payer model (for example "Southern Uniforms approves every order"
 * on an allowance contract) is mapped to the matching current choice when a staff member who may edit the contract opens it, so the
 * step only ever shows current choices. The change goes through ContractParts::save() (the contract lock, the permission check, the
 * rules and the audit rows of a normal edit), touches only the draft side and does nothing the second time.
 */
final class ApprovalModeMove
{
    public function __construct(private readonly ContractParts $parts) {}

    /**
     * The current choice for a stored mode that is not one, as the new approval and over-the-limit approver. Null when the mode is current.
     *
     * @return array{mode: string, over_allocation_approver: string|null}|null
     */
    public static function target(string $mode, ?string $payer): ?array
    {
        $allowed = SetupChoices::approvalFor($payer);

        if (in_array($mode, $allowed, true) || ! isset(ApprovalBlock::MODES[$mode])) {
            return null;
        }

        if (in_array('over_allocation_only', $allowed, true)) {
            return ['mode' => 'over_allocation_only', 'over_allocation_approver' => $mode === 'client_admin' ? 'client_admin' : 'su'];
        }

        return ['mode' => in_array('su', $allowed, true) && in_array($mode, ['both', 'su'], true) ? 'su' : 'none', 'over_allocation_approver' => null];
    }

    /** @return bool whether a mode was mapped */
    public function move(Staff $by): bool
    {
        $part = ContractPartName::Ordering;
        $token = $this->parts->token($part);
        $blocks = app(ContractBoards::class)->stored()[$part->value] ?? [];

        foreach ($blocks as $at => $block) {
            if ($block['type'] !== 'approval') {
                continue;
            }

            $map = self::target((string) ($block['data']['mode'] ?? ''), SetupChoices::storedPayer());

            if ($map === null) {
                return false;
            }

            $blocks[$at]['data'] = [...$block['data'], ...$map];
            $this->parts->save($part, $blocks, $by, $token);

            return true;
        }

        return false;
    }
}
