<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Illuminate\Validation\Rule;

/**
 * Who pays for what. OrderRules::whoPays maps each model to what the order engine does: `allowance` (allowance
 * funded, the rest by card if allowed), `employer` (company pays all, no card), `person` (card for all, no allowance).
 */
final class WhoPaysBlock extends Block
{
    public const MODELS = [
        'allowance' => 'The company pays the allowance; the person pays the rest',
        'employer' => 'The company pays for everything',
        'person' => 'The person pays for everything',
    ];

    public function type(): string
    {
        return 'who_pays';
    }

    public function label(): string
    {
        return 'Who pays';
    }

    public function description(): string
    {
        return 'Who pays for each order. One choice for the whole contract, so everyone is treated alike.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Payments;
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
            'payer_model' => ['required', Rule::in(array_keys(self::MODELS))],
            'card_extras_allowed' => ['required', 'boolean'],
        ];
    }

    public function fields(): array
    {
        return [
            Radio::make('payer_model')->label('Who pays?')->options(self::MODELS)->default('allowance')->required(),
            Toggle::make('card_extras_allowed')->label('People may pay by card for what the company doesn’t cover')->default(true)
                ->helperText('Used only when the company pays an allowance. Off means an order past the allowance is refused. If the person pays for everything, card is always allowed.'),
        ];
    }
}
