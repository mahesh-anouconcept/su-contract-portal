<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/**
 * Who approves orders, and how long a request waits. The order engine (OrderRules, OrderApprovals) reads
 * these exact values, so each mode and approver here means one thing there.
 */
final class ApprovalBlock extends Block
{
    public const MODES = [
        'none' => 'No approval: every order goes straight through',
        'su' => 'Southern Uniforms approves every order',
        'client_admin' => 'A client admin approves every order',
        'both' => 'A client admin approves first, then Southern Uniforms',
        'over_allocation_only' => 'Only orders that go past the allowance need approval',
    ];

    public const APPROVERS = ['su' => 'Southern Uniforms', 'client_admin' => 'A client admin'];

    public const MODE_TIPS = [
        'none' => 'Orders are sent as soon as they are placed. Nobody is asked to approve.',
        'su' => 'Every order waits until Southern Uniforms approves it.',
        'client_admin' => 'Every order waits until a client admin approves it.',
        'both' => 'A client admin approves first, then Southern Uniforms. The order waits for both.',
        'over_allocation_only' => 'Orders inside the allowance go straight through. An order that goes past it waits for approval.',
    ];

    public const APPROVER_TIPS = [
        'su' => 'Southern Uniforms decides on orders that go past the allowance.',
        'client_admin' => 'A client admin decides on orders that go past the allowance.',
    ];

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

    public function fields(): array
    {
        return [
            Radio::make('mode')->label('Which orders need approval?')->options(OptionHints::options(self::MODES, self::MODE_TIPS))->default('over_allocation_only')->required()->live(),
            Radio::make('over_allocation_approver')->label('Who approves an order past the allowance?')->options(OptionHints::options(self::APPROVERS, self::APPROVER_TIPS))->default('su')
                ->visible(fn ($get): bool => $get('mode') === 'over_allocation_only' && AllowanceBlock::contractHasAllowance())
                ->required(fn ($get): bool => $get('mode') === 'over_allocation_only' && AllowanceBlock::contractHasAllowance()),
            TextInput::make('expiry_days')->label('Request expires after (days)')->integer()->minValue(1)->maxValue(90)->default(14)->required()->hintIcon('heroicon-o-information-circle', tooltip: 'An approval request nobody answers lapses after this long.'),
        ];
    }
}
