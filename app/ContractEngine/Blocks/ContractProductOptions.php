<?php

namespace App\ContractEngine\Blocks;

use App\Lunar\Models\ContractProduct;
use Illuminate\Container\Attributes\Scoped;
use Lunar\Models\Product;

/**
 * The current contract's products (task 6A's contract_products), for the blocks that name them.
 * Looked up once per request. Only this contract's products are ever listed or accepted.
 */
#[Scoped]
final class ContractProductOptions
{
    /** @var array<int, string>|null */
    private ?array $options = null;

    /**
     * Product id => name.
     *
     * @return array<int, string>
     */
    public function options(): array
    {
        return $this->options ??= Product::query()
            ->whereIn('id', ContractProduct::query()->select('product_id'))
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => (string) ($product->translateAttribute('name') ?: 'Product '.$product->id)])
            ->sort()
            ->all();
    }

    /**
     * Are all of these (distinct) product ids products of the current contract? Always asks the
     * database, so a save never trusts a remembered list.
     *
     * @param  list<int>  $ids
     */
    public function containsAll(array $ids): bool
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] || ContractProduct::query()->whereIn('product_id', $ids)->count() === count($ids);
    }

    public function count(): int
    {
        return count($this->options());
    }
}
