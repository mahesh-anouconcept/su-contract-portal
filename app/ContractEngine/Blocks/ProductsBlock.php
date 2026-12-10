<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Text;

/**
 * Product selection and prices. The products and their prices live in the catalogue tables
 * (task 6A); this block holds the contract's display setting and shows how many are selected.
 */
final class ProductsBlock extends Block
{
    public const SHOW = 'show';

    public const HIDE = 'hide';

    public function type(): string
    {
        return 'products';
    }

    public function label(): string
    {
        return 'Product selection and prices';
    }

    public function description(): string
    {
        return 'The products this contract sells and their prices are chosen in the catalogue. Here you decide whether people see prices.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::ProductsPrices;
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
        return ['price_display' => ['required', 'in:'.self::SHOW.','.self::HIDE]];
    }

    public function fields(): array
    {
        return [
            Radio::make('price_display')->label('Show prices to the people ordering?')->options([self::SHOW => 'Yes, show prices', self::HIDE => 'No, hide prices (for example when an allowance covers everything)'])->default(self::SHOW)->required(),
            Text::make(fn (): string => app(ContractProductOptions::class)->count().' products selected for this contract. Add more in the catalogue before going live.')->color('gray'),
        ];
    }
}
