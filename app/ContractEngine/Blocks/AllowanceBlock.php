<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use App\Models\ContractPart;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/**
 * Yearly allowance settings: the one source for when allowance periods reset, how long they last and the
 * cover window. The engine reads them from the contract version (App\Allowances\AllowanceTerms; the cover
 * window through TimeWindows). The allowance groups and rules (who gets how many of what) are set up
 * separately, in the staff Allowances set-up.
 */
final class AllowanceBlock extends Block
{
    public const PERIODS = [6 => '6 months', 12 => '12 months (a year)', 18 => '18 months', 24 => '24 months', 36 => '36 months'];

    /** Does the contract in context have an allowance (this block saved, with its period set)? */
    public static function contractHasAllowance(): bool
    {
        $part = ContractPart::query()->where('part', ContractPartName::Ordering->value)->first();
        $blocks = $part === null ? [] : $part->blocks;

        foreach ($blocks as $block) {
            if ($block['type'] === 'allowance' && isset($block['data']['period_months'])) {
                return true;
            }
        }

        return false;
    }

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
        return 'How often allowances reset, how long a period lasts, and how many days after delivery staff can still cover a card item from the allowance. Groups and quantities are set up with the allowance rules.';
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
            Radio::make('reset_basis')->label('When does it reset?')->options(OptionHints::options(['anniversary' => 'On each person’s start-date anniversary', 'fixed_date' => 'On one fixed date for everyone'], ['anniversary' => 'Each person’s allowance starts again on the yearly date they started. Resets fall on different days.', 'fixed_date' => 'Everyone’s allowance starts again on the same date. You choose the date next.']))->default('anniversary')->required()->live(),
            DatePicker::make('fixed_reset_date')->label('Fixed reset date')->native(false)->displayFormat('j M Y')->visible(fn ($get): bool => $get('reset_basis') === 'fixed_date')->required(fn ($get): bool => $get('reset_basis') === 'fixed_date'),
            TextInput::make('cover_days')->label('Cover window (days after delivery)')->integer()->minValue(0)->maxValue(365)->default(60)->required(),
        ];
    }
}
