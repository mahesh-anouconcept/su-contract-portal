<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Schemas\Components\Text;

/**
 * Product selection and prices. The products and their prices live in the catalogue tables
 * (task 6A); this block has no settings of its own and shows how many are selected. It stays
 * because a contract is not complete without it. (`price_display` was removed in B4a: nothing read it.)
 */
final class ProductsBlock extends Block
{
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
        return 'The products this contract sells and their prices are chosen in the catalogue.';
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
        return [];
    }

    public function fields(): array
    {
        return [
            Text::make(fn (): string => app(ContractProductOptions::class)->count().' products selected for this contract. Add more in the catalogue before going live.')->color('gray'),
        ];
    }
}
