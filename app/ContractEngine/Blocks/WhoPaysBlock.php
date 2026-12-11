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
            // Card is the only way a person pays for everything, so that model needs no answer here.
            'card_extras_allowed' => ['required_unless:payer_model,person', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        $data['card_extras_allowed'] = $data['payer_model'] === 'person' ? true : (bool) $data['card_extras_allowed'];

        return $data;
    }

    public function fields(): array
    {
        return [
            Radio::make('payer_model')->label('Who pays?')->options(self::MODELS)->default('allowance')->required()->live()
                ->descriptions([
                    'allowance' => 'Each person has an allowance. Items it covers are paid by the company, and the person pays the rest.',
                    'employer' => 'An order still goes through the person’s allowance first for the products it covers (entitlement, then approval, and the company pays). The company pays the rest, and nobody pays by card. The person’s allowance balance falls as they order.',
                    'person' => 'The person pays for everything by card. Allowances are not used.',
                ]),
            Toggle::make('card_extras_allowed')->label('People may pay by card for what the company doesn’t cover')->default(true)
                ->visible(fn ($get): bool => $get('payer_model') !== 'person')
                ->helperText('Used only when the company pays an allowance. Off means an order past the allowance is refused.'),
        ];
    }
}
