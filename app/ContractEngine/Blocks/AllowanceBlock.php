<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/**
 * Yearly allowance settings. The allowance groups and rules (who gets how many of what) belong
 * to task 12A's tables; this block holds the contract-wide settings its engine reads.
 * Provisional until 12A is built.
 */
final class AllowanceBlock extends Block
{
    public const PERIODS = [6 => '6 months', 12 => '12 months (a year)', 18 => '18 months', 24 => '24 months', 36 => '36 months'];

    public function type(): string
    {
        return 'allowance';
    }

    public function label(): string
    {
        return 'Yearly allowance per person';
    }

    public function description(): string
    {
        return 'How often allowances reset and whether a change reaches back to items already bought. Groups and quantities are set up with the allowance rules.';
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
            'period_months' => ['required', 'integer', Rule::in(array_keys(self::PERIODS))],
            'reset_basis' => ['required', Rule::in(['anniversary', 'fixed_date'])],
            'fixed_reset_date' => ['nullable', 'required_if:reset_basis,fixed_date', 'date_format:Y-m-d'],
            'retroactive_policy' => ['required', Rule::in(['forward_only', 'cover'])],
            'cover_days' => ['required', 'integer', 'min:0', 'max:365'],
        ];
    }

    public function attributes(): array
    {
        return ['fixed_reset_date' => 'reset date', 'cover_days' => 'cover window'];
    }

    public function fields(): array
    {
        return [
            Select::make('period_months')->label('Allowance period')->options(self::PERIODS)->default(12)->required(),
            Radio::make('reset_basis')->label('When does it reset?')->options(['anniversary' => 'On each person’s start-date anniversary', 'fixed_date' => 'On one fixed date for everyone'])->default('anniversary')->required()->live(),
            DatePicker::make('fixed_reset_date')->label('Fixed reset date')->native(false)->displayFormat('j M Y')->visible(fn ($get): bool => $get('reset_basis') === 'fixed_date')->required(fn ($get): bool => $get('reset_basis') === 'fixed_date'),
            Radio::make('retroactive_policy')->label('When the allowance changes')->options(['forward_only' => 'Only from now on', 'cover' => 'Cover items already bought in the cover window'])->default('forward_only')->required(),
            TextInput::make('cover_days')->label('Cover window (days after delivery)')->integer()->minValue(0)->maxValue(365)->default(60)->required(),
        ];
    }
}
