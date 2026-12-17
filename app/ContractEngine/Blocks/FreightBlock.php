<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Filament\MoneyInput;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/**
 * Freight, decided at setup. In "included in the item price" mode the SKU price already carries
 * the shipping, so no freight line is added. Otherwise the charge is flat per order, flat per
 * delivery address or by weight band, in integer cents, with an optional free-freight threshold.
 * Individual products can be marked "price includes shipping", which removes their share.
 * Settings that don't apply to the chosen mode are dropped. Checkout (13A) and invoices (15) read it.
 */
final class FreightBlock extends Block
{
    public const MODES = [
        'free' => 'Free freight',
        'employer' => 'The employer pays freight',
        'employee' => 'The person pays freight',
        'included' => 'Included in the item price',
    ];

    public const BASES = ['flat_per_order' => 'A flat amount per order', 'flat_per_address' => 'A flat amount per delivery address', 'weight_band' => 'By weight band'];

    public const MODE_TIPS = [
        'free' => 'No freight is added to any order.',
        'employer' => 'Freight is added to the invoice the company pays. The person is not charged.',
        'employee' => 'Freight is added to the order and the person pays it by card.',
        'included' => 'Freight is already in the item prices, so nothing extra is added.',
    ];

    public const BASE_TIPS = [
        'flat_per_order' => 'One amount is charged for each order, however much it weighs.',
        'flat_per_address' => 'One amount is charged for each delivery address in an order.',
        'weight_band' => 'The charge depends on the order’s weight. You set the weight bands and their prices.',
    ];

    public const MAX_BANDS = 10;

    public const MAX_PRODUCTS = 500;

    public function type(): string
    {
        return 'freight';
    }

    public function label(): string
    {
        return 'Freight';
    }

    public function description(): string
    {
        return 'Who pays freight and how it is worked out. Choose “Included in the item price” when prices already carry the shipping, so no freight is added. Not active yet: checkout does not charge freight, so only “Free freight” and “Included in the item price” can be published. Charged freight comes later.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Delivery;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(array_keys(self::MODES))],
            'charge_basis' => ['nullable', 'required_if:mode,employer,employee', Rule::in(array_keys(self::BASES))],
            'flat_cents' => ['nullable', 'required_if:charge_basis,flat_per_order,flat_per_address', 'integer', 'min:0', 'max:'.self::MAX_CENTS],
            'weight_bands' => ['nullable', 'required_if:charge_basis,weight_band', 'array', 'max:'.self::MAX_BANDS],
            'weight_bands.*.up_to_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
            'weight_bands.*.price_cents' => self::cents(),
            'free_over_cents' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_CENTS],
            'price_includes_shipping' => ['nullable', 'array', 'max:'.self::MAX_PRODUCTS],
            'price_includes_shipping.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    public function attributes(): array
    {
        return ['charge_basis' => 'way freight is charged', 'flat_cents' => 'freight amount', 'weight_bands' => 'weight bands', 'free_over_cents' => 'free freight threshold', 'weight_bands.*.up_to_grams' => 'weight', 'weight_bands.*.price_cents' => 'band price'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        $charged = in_array($data['mode'], ['employer', 'employee'], true);
        $basis = $charged ? $data['charge_basis'] : null;

        $bands = $basis === 'weight_band' ? array_values($data['weight_bands'] ?? []) : [];
        usort($bands, fn (array $a, array $b): int => $a['up_to_grams'] <=> $b['up_to_grams']);

        return [
            'mode' => $data['mode'],
            'charge_basis' => $basis,
            'flat_cents' => in_array($basis, ['flat_per_order', 'flat_per_address'], true) ? $data['flat_cents'] : null,
            'weight_bands' => $bands,
            'free_over_cents' => $charged ? ($data['free_over_cents'] ?? null) : null,
            'price_includes_shipping' => $charged ? array_values(array_unique($data['price_includes_shipping'] ?? [])) : [],
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function check(array $data): void
    {
        $grams = array_column($data['weight_bands'], 'up_to_grams');

        if (count(array_unique($grams)) !== count($grams)) {
            throw new ContractRulesRefused('Each weight band needs a different weight limit.');
        }

        if (! app(ContractProductOptions::class)->containsAll($data['price_includes_shipping'])) {
            throw new ContractRulesRefused('“Price includes shipping” can only be set for products in this contract.');
        }
    }

    public function fields(): array
    {
        $charged = fn ($get): bool => in_array($get('mode'), ['employer', 'employee'], true);

        return [
            Radio::make('mode')->label('Freight')->options(OptionHints::options(self::MODES, self::MODE_TIPS))->default('free')->required()->live(),
            Radio::make('charge_basis')->label('How is it charged?')->options(OptionHints::options(self::BASES, self::BASE_TIPS))->visible($charged)->required($charged)->live(),
            MoneyInput::make('flat_cents')->label('Freight amount')->visible(fn ($get): bool => $charged($get) && in_array($get('charge_basis'), ['flat_per_order', 'flat_per_address'], true))->required(fn ($get): bool => $charged($get) && in_array($get('charge_basis'), ['flat_per_order', 'flat_per_address'], true)),
            Repeater::make('weight_bands')->label('Weight bands')->schema([
                TextInput::make('up_to_grams')->label('Up to (grams)')->integer()->minValue(1)->maxValue(1000000)->required(),
                MoneyInput::make('price_cents')->label('Freight for this band')->required(),
            ])->columns(2)->defaultItems(0)->maxItems(self::MAX_BANDS)->addActionLabel('Add a weight band')->visible(fn ($get): bool => $charged($get) && $get('charge_basis') === 'weight_band')->hintIcon('heroicon-o-information-circle', tooltip: 'A parcel pays the first band it fits in.'),
            MoneyInput::make('free_over_cents')->label('Free freight when an order is over (optional)')->visible($charged)->hintIcon('heroicon-o-information-circle', tooltip: 'Leave empty for no free-freight threshold.'),
            Select::make('price_includes_shipping')->label('Products whose price includes shipping')->multiple()->options(fn (): array => app(ContractProductOptions::class)->options())->searchable()->visible($charged)
                ->hintIcon('heroicon-o-information-circle', tooltip: 'These products add no freight, because their price already carries it.'),
        ];
    }
}
