<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;

/**
 * Who approves orders, and how long a request waits. The order engine (OrderRules, OrderApprovals) reads
 * these exact values, so each mode and approver here means one thing there.
 */
final class ApprovalBlock extends Block
{
    /** Every mode the engine runs. Only SetupChoices::approvalFor() are offered; the others (an older mode) keep working but are not a choice. */
    public const MODES = [...SetupChoices::APPROVAL, 'over_allocation_only' => SetupChoices::APPROVAL_OVER, ...SetupChoices::APPROVAL_RETIRED];

    public const APPROVERS = SetupChoices::APPROVER_NAMES;

    public const MODE_TIPS = [...SetupChoices::APPROVAL_TIPS, 'both' => 'A client admin approves first, then Southern Uniforms. The order waits for both.'];

    public const APPROVER_TIPS = SetupChoices::OVER_APPROVER_TIPS;

    public function type(): string
    {
        return 'approval';
    }

    public function label(): string
    {
        return 'Approval';
    }

    public function description(): string
    {
        return 'Who must approve an order before it is sent. Every contract needs this block. Without it, Southern Uniforms approves every order.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Ordering;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function required(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(array_keys(self::MODES))],
            'over_allocation_approver' => ['nullable', 'required_if:mode,over_allocation_only', Rule::in(array_keys(self::APPROVERS))],
            'expiry_days' => ['required', 'integer', 'min:1', 'max:90'],
        ];
    }

    public function attributes(): array
    {
        return ['over_allocation_approver' => 'approver for orders past the allowance'];
    }

    /**
     * Only the over-allowance mode uses the approver, so it is not kept for any other mode.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        if ($data['mode'] !== 'over_allocation_only') {
            $data['over_allocation_approver'] = null;
        }

        return $data;
    }

    /**
     * The approver is asked only when the contract has an allowance. Without one it is not asked and not checked: Southern Uniforms, the
     * engine's own default (OrderRules::overAllocationApprover).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function completeHidden(array $values): array
    {
        if (($values['mode'] ?? null) === 'over_allocation_only' && ! AllowanceBlock::contractHasAllowance() && blank($values['over_allocation_approver'] ?? null)) {
            $values['over_allocation_approver'] = 'su';
        }

        return $values;
    }

    /**
     * The choices of "Do orders need approval?" for this contract's payer model. A stored mode that is not one of them is listed, greyed and
     * marked, so it is seen and never silently changed; nobody can pick it again.
     *
     * @return array<string, HtmlString|string>
     */
    private static function offered(?string $stored): array
    {
        $allowed = SetupChoices::approvalFor(SetupChoices::storedPayer());
        $options = OptionHints::options(array_intersect_key(SetupChoices::approvalLabels(), array_flip($allowed)), self::MODE_TIPS);

        if ($stored !== null && ! in_array($stored, $allowed, true) && isset(self::MODES[$stored])) {
            $options[$stored] = self::MODES[$stored].' (not a current choice)';
        }

        return $options;
    }

    public function fields(): array
    {
        return [
            Radio::make('mode')->label('Do orders need approval?')->options(fn ($state): array => self::offered(is_string($state) ? $state : null))
                ->disableOptionWhen(fn (string $value): bool => ! in_array($value, SetupChoices::approvalFor(SetupChoices::storedPayer()), true))
                ->default(fn (): ?string => SetupChoices::storedPayer() === 'person' ? 'none' : null)->required()->live(),
            Radio::make('over_allocation_approver')->label('Who approves an order over the limit?')->options(OptionHints::options(SetupChoices::OVER_APPROVER, self::APPROVER_TIPS))->default('su')
                ->visible(fn ($get): bool => $get('mode') === 'over_allocation_only' && AllowanceBlock::contractHasAllowance())
                ->required(fn ($get): bool => $get('mode') === 'over_allocation_only' && AllowanceBlock::contractHasAllowance()),
            TextInput::make('expiry_days')->label('Request expires after (days)')->integer()->minValue(1)->maxValue(90)->default(14)->required()->hintIcon('heroicon-o-information-circle', tooltip: 'An approval request nobody answers lapses after this long.'),
        ];
    }
}
