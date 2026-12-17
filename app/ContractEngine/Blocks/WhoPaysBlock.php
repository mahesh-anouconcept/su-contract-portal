<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\Components\DecorationPayerMove;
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

    /** What each answer means and does, shown in its (i) tooltip. */
    public const TIPS = [
        'allowance' => 'Each person has an allowance. Items it covers are paid by the company, and the person pays the rest by card.',
        'employer' => 'An order goes through the person’s allowance first for the products it covers (entitlement, then approval). The company pays the rest, and nobody pays by card.',
        'person' => 'The person pays for everything by card. Allowances are not used.',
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
            // Moved here from Embroidery: the company pays for decoration whatever the choice above says.
            'employer_pays_decoration' => ['sometimes', 'boolean'],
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
            Radio::make('payer_model')->label('Who pays?')->options(OptionHints::options(self::MODELS, self::TIPS))->default('allowance')->required()->live(),
            Toggle::make('card_extras_allowed')->label('People may pay by card for what the company doesn’t cover')->default(true)
                ->visible(fn ($get): bool => $get('payer_model') !== 'person')
                ->hintIcon('heroicon-o-information-circle', tooltip: 'Used only when the company pays an allowance. Off means an order past the allowance is refused.'),
            Toggle::make('employer_pays_decoration')->label('The employer always pays for decoration')->default(false)
                ->visible(fn (): bool => DecorationPayerMove::contractHasDecoration())
                ->hintIcon('heroicon-o-information-circle', tooltip: 'Off means decoration follows the choice above. Decoration is not charged at checkout yet, so this is recorded for when it is.'),
        ];
    }
}
