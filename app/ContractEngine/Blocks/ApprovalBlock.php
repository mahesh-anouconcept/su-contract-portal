<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/** Orders that go past a person's allowance need approval. Task 12B's engine reads this. */
final class ApprovalBlock extends Block
{
    public const APPROVERS = ['manager' => 'The person’s manager', 'client_admin' => 'A client admin', 'southern_uniforms' => 'Southern Uniforms'];

    public function type(): string
    {
        return 'approval';
    }

    public function label(): string
    {
        return 'Approval over allowance';
    }

    public function description(): string
    {
        return 'An order that goes past a person’s allowance waits for approval. Without this block, it is refused instead.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Ordering;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'approver' => ['required', Rule::in(array_keys(self::APPROVERS))],
            'expiry_days' => ['required', 'integer', 'min:1', 'max:90'],
        ];
    }

    public function fields(): array
    {
        return [
            Radio::make('approver')->label('Who approves?')->options(self::APPROVERS)->default('manager')->required(),
            TextInput::make('expiry_days')->label('Request expires after (days)')->integer()->minValue(1)->maxValue(90)->default(14)->required()->helperText('An approval request nobody answers lapses after this long.'),
        ];
    }
}
