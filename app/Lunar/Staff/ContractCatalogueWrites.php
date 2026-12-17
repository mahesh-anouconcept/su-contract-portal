<?php

namespace App\Lunar\Staff;

use App\Auth\StaffContracts;
use App\Exceptions\ContractMismatch;
use App\Lunar\Catalogue;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lunar\Models\Currency;

/**
 * The only way staff choose what a contract sells and at what price. Every call checks the
 * permission, works inside the named contract (so contract scope and ownership checks apply to
 * every row), and writes through audited models, one row at a time, in one transaction. Prices are
 * read and written only through the guarded Catalogue service and the contract-checked Price model.
 */
final class ContractCatalogueWrites
{
    use ActsAsStaff;

    public const MAX_PRICE_CENTS = 99_999_999;

    public function __construct(private readonly Catalogue $catalogue, private readonly ContractContext $context) {}

    /**
     * Makes the contract sell exactly these products. Removing a product also removes its variants
     * and prices from the contract (each an audited delete).
     *
     * @param  list<int>  $productIds
     * @param  list<int>|null  $loadedProductIds  the set the person's screen was showing; if the stored set differs, the save is refused
     */
    public function setProducts(Contract $contract, array $productIds, ?array $loadedProductIds = null): void
    {
        $this->actor('Update:ContractProduct');
        $clean = $this->validated(['product_ids' => $productIds], [
            'product_ids' => ['present', 'array'],
            'product_ids.*' => ['integer', Rule::exists((new Product)->getTable(), 'id')],
        ]);

        $this->inContract($contract, function () use ($clean, $loadedProductIds): void {
            // Archived products are left out: they are neither listed nor removed, so they never block a save.
            $live = Product::query()->select('id')->toBase();
            $wanted = Product::query()->whereKey(array_map('intval', $clean['product_ids']))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $current = ContractProduct::query()->whereIn('product_id', $live)->lockForWrite()->get()->keyBy('product_id');

            if ($loadedProductIds !== null) {
                $this->assertUnchanged($current->keys()->map(fn (mixed $id): int => (int) $id)->all(), $loadedProductIds);
            }

            foreach (array_diff($wanted, $current->keys()->all()) as $productId) {
                $this->sellProduct($productId);
            }

            foreach ($current->reject(fn (ContractProduct $row): bool => in_array($row->product_id, $wanted, true)) as $row) {
                foreach (ContractProductVariant::query()->where('product_id', $row->product_id)->get() as $selection) {
                    $this->removeVariant($selection);
                }
                $row->delete();
            }
        }, lock: true);
    }

    /**
     * Makes the contract sell exactly these variants of one of its products.
     *
     * @param  list<int>  $variantIds
     * @param  list<int>|null  $loadedVariantIds  the set the person's screen was showing; if the stored set differs, the save is refused
     */
    public function setVariants(Contract $contract, Product $product, array $variantIds, ?array $loadedVariantIds = null): void
    {
        $this->actor('Update:ContractProduct');
        $clean = $this->validated(['variant_ids' => $variantIds], ['variant_ids' => ['present', 'array'], 'variant_ids.*' => ['integer']]);
        $wanted = array_values(array_unique(array_map('intval', $clean['variant_ids'])));

        $this->inContract($contract, function () use ($product, $wanted, $loadedVariantIds): void {
            if (! ContractProduct::query()->where('product_id', $product->getKey())->lockForWrite()->exists()) {
                throw new ContractMismatch('This contract does not sell that product.');
            }

            if (ProductVariant::query()->where('product_id', $product->getKey())->whereKey($wanted)->count() !== count($wanted)) {
                throw new ContractMismatch('A chosen variant does not belong to that product.');
            }

            $current = ContractProductVariant::query()->where('product_id', $product->getKey())->get()->keyBy('product_variant_id');

            if ($loadedVariantIds !== null) {
                $this->assertUnchanged($current->keys()->map(fn (mixed $id): int => (int) $id)->all(), $loadedVariantIds);
            }

            foreach (array_diff($wanted, $current->keys()->all()) as $variantId) {
                $this->sellVariant($product->getKey(), $variantId);
            }

            foreach ($current->reject(fn (ContractProductVariant $selection): bool => in_array($selection->product_variant_id, $wanted, true)) as $selection) {
                $this->removeVariant($selection);
            }
        }, lock: true);
    }

    /** Adds or removes one variant of a product the contract sells, leaving every other variant as it is. */
    public function changeVariant(Contract $contract, ProductVariant $variant, bool $sell, ?string $reason = null): void
    {
        $this->actor('Update:ContractProduct');

        $this->inContract($contract, function () use ($variant, $sell, $reason): void {
            $selection = ContractProductVariant::query()->where('product_variant_id', $variant->getKey())->lockForWrite()->first();

            if ($sell && $selection === null) {
                if (! ContractProduct::query()->where('product_id', $variant->product_id)->exists()) {
                    throw new ContractMismatch('This contract does not sell that product.');
                }

                $this->sellVariant($variant->product_id, $variant->getKey(), $reason);
            } elseif (! $sell && $selection !== null) {
                $this->removeVariant($selection, $reason);
            }
        }, lock: true);
    }

    /**
     * Sets the contract's single-unit AUD price for a variant it sells. The reason is stored on the
     * price's audit row, which also holds the before and after values.
     */
    public function setPrice(Contract $contract, ProductVariant $variant, int|string $cents, string $reason): Price
    {
        $this->actor('Update:ContractPrice');
        $clean = $this->validated(['cents' => $cents, 'reason' => $reason], [
            'cents' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PRICE_CENTS],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        return $this->inContract($contract, function () use ($variant, $clean): Price {
            if (! ContractProductVariant::query()->where('product_variant_id', $variant->getKey())->lockForWrite()->exists()) {
                throw new ContractMismatch('This contract does not sell that variant.');
            }

            $price = $this->catalogue->priceRow($variant);

            if ($price === null) {
                $currencyId = Currency::query()->where('code', 'AUD')->where('decimal_places', 2)->value('id')
                    ?? throw ValidationException::withMessages(['price' => 'The AUD currency is missing. Add it in the catalogue settings before setting prices.']);
                $price = new Price;
                $price->forceFill([
                    'priceable_type' => ProductVariant::morphName(),
                    'priceable_id' => $variant->getKey(),
                    'customer_group_id' => CustomerGroup::query()->sole()->getKey(),
                    'currency_id' => $currencyId,
                ]);
            }

            $price->fill(['price' => (int) $clean['cents']]);
            $price->changeReason = (string) $clean['reason'];
            $price->save();

            return $price;
        }, lock: true);
    }

    /**
     * Apply the staff grid's server-staged changes as one transaction. Check each stored value
     * against the preview so an edit cannot overwrite another person's changes.
     *
     * @param  array<int, array{wasSold: bool, before: ?int, sell: bool, price: ?int}>  $rows
     */
    public function saveGrid(Contract $contract, array $rows, string $reason): void
    {
        $this->actor('ViewAny:ContractCatalogue');
        $reason = trim($reason);
        $this->validated(['reason' => $reason], ['reason' => ['required', 'string', 'min:3', 'max:200']]);

        $this->inContract($contract, function () use ($contract, $rows, $reason): void {
            ksort($rows);
            $variants = ProductVariant::query()->whereHas('product')->whereKey(array_keys($rows))->get()->keyBy('id');
            foreach ($rows as $id => $row) {
                $variant = $variants->get($id) ?? throw new ContractMismatch('A pending variant is no longer in the catalogue.');
                $selection = ContractProductVariant::query()->where('product_variant_id', $id)->lockForWrite()->first();
                $storedPrice = $selection === null ? null : $this->catalogue->priceRow($variant)?->getRawOriginal('price');

                if (($selection !== null) !== $row['wasSold'] || ($storedPrice === null ? null : (int) $storedPrice) !== $row['before']) {
                    throw ValidationException::withMessages(['price' => "SKU {$variant->sku} changed since your preview. Discard and review the latest prices."]);
                }

                if ($row['sell'] !== $row['wasSold']) {
                    $this->actor('Update:ContractProduct');
                    if ($selection === null) {
                        $this->sellProduct($variant->product_id, $reason);
                        $this->sellVariant($variant->product_id, $id, $reason);
                    } else {
                        $this->removeVariant($selection, $reason);
                    }
                }

                if ($row['sell'] && $row['price'] !== $row['before'] && $row['price'] !== null) {
                    $this->setPrice($contract, $variant, $row['price'], $reason);
                }
            }
        }, lock: true);
    }

    /** The contract's current single-unit price for a variant it sells, in cents, or null if it has none. */
    public function currentPrice(Contract $contract, ProductVariant $variant): ?int
    {
        $this->actor('ViewAny:ContractCatalogue');

        return $this->inContract($contract, function () use ($variant): ?int {
            if (! ContractProductVariant::query()->where('product_variant_id', $variant->getKey())->exists()) {
                return null;
            }

            $price = $this->catalogue->priceRow($variant);

            return $price === null ? null : (int) $price->getRawOriginal('price');
        });
    }

    /**
     * What the contract sells: its product ids, its variants (product id by variant id) and its
     * prices in cents by variant id.
     *
     * @return array{products: list<int>, variants: array<int, int>, prices: array<int, int>}
     */
    public function overview(Contract $contract): array
    {
        $this->actor('ViewAny:ContractCatalogue');

        return $this->inContract($contract, fn (): array => [
            'products' => ContractProduct::query()->whereIn('product_id', Product::query()->select('id')->toBase())->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all(),
            'variants' => ContractProductVariant::query()->pluck('product_id', 'product_variant_id')->map(fn (mixed $id): int => (int) $id)->all(),
            'prices' => $this->catalogue->unitPricesByVariant(),
        ]);
    }

    /**
     * The catalogue's products a person may pick from, by name or SKU (at most 50), or the named ones. Product id => name. The catalogue
     * is shared by every contract, so nothing here is contract data; picking is what Update:ContractProduct allows.
     *
     * @param  list<int>  $only  when given, just these products' names
     * @return array<int, string>
     */
    public function productChoices(string $search, array $only = [], bool $activeOnly = false): array
    {
        $this->actor('Update:ContractProduct');
        $pattern = '%'.addcslashes($search, '%_\\').'%';

        return Product::query()
            ->when($activeOnly, fn (Builder $query): Builder => $query->where('status', 'published')->whereHas('variants'))
            ->when($only !== [], fn (Builder $query): Builder => $query->whereKey(array_map('intval', $only)))
            ->when($only === [], fn (Builder $query): Builder => $query->where(fn (Builder $match): Builder => $match
                ->whereLike('attribute_data->name->value->'.app()->getLocale(), $pattern)
                ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->whereLike('sku', $pattern))))
            ->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => (string) ($product->translateAttribute('name') ?: 'Product '.$product->id)])->all();
    }

    /**
     * Makes every variant of these products sold by the contract, with no price yet, through the same grid save (one transaction, audited,
     * checked against what is stored). A variant already sold is left as it is.
     *
     * @param  list<int|string>  $productIds
     */
    public function addProducts(Contract $contract, array $productIds, string $reason): void
    {
        $this->actor('Update:ContractProduct');
        $valid = $this->validated(['products' => $productIds], ['products' => ['required', 'array', 'max:50'], 'products.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $ids = array_map('intval', (array) $valid['products']);
        $variants = ProductVariant::query()->whereIn('product_id', $ids)->whereHas('product')->get();

        if ($variants->pluck('product_id')->unique()->count() !== count($ids)) {
            throw ValidationException::withMessages(['products' => 'Each selected product must still exist and have at least one catalogue variant.']);
        }

        $sold = $this->overview($contract)['variants'];
        $rows = [];

        foreach ($variants as $variant) {
            isset($sold[$variant->id]) || $rows[$variant->id] = ['wasSold' => false, 'before' => null, 'sell' => true, 'price' => null];
        }

        $rows === [] || $this->saveGrid($contract, $rows, $reason);
    }

    /**
     * Which of these products are active: published, not archived, and holding at least one variant. Reads the shared catalogue only.
     *
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    public static function activeProductIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));

        return $ids === [] ? [] : Product::query()->whereKey($ids)->where('status', 'published')->whereHas('variants')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Puts these active products on a new contract, each variant at the catalogue's reference price (its base price) when it has one. A
     * variant with no base price is sold without a price, and Products and prices asks for one. The same audited saves as the staff grid.
     *
     * @param  list<int|string>  $productIds
     */
    public function startProducts(Contract $contract, array $productIds, string $reason): void
    {
        $this->actor('Update:ContractProduct');
        $valid = $this->validated(['products' => $productIds], ['products' => ['required', 'array', 'min:1', 'max:50'], 'products.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $ids = array_map('intval', (array) $valid['products']);

        if (count(self::activeProductIds($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['products' => 'Each selected product must be in the active catalogue and have at least one variant.']);
        }

        $rows = [];

        foreach (ProductVariant::query()->whereIn('product_id', $ids)->get() as $variant) {
            $rows[$variant->id] = ['wasSold' => false, 'before' => null, 'sell' => true, 'price' => $variant->basePriceCents()];
        }

        $this->saveGrid($contract, $rows, $reason);
    }

    /**
     * @param  list<int>  $stored
     * @param  list<int>  $loaded
     */
    private function assertUnchanged(array $stored, array $loaded): void
    {
        $loaded = array_map('intval', $loaded);
        sort($stored);
        sort($loaded);

        if ($stored !== $loaded) {
            throw ValidationException::withMessages(['list' => 'This list changed since you opened it. Reload']);
        }
    }

    /**
     * Adds a product to the contract. A removed row is soft-deleted but still holds the unique key,
     * so it is restored (an audited restore) rather than inserted again. Call inside the contract.
     */
    private function sellProduct(int $productId, ?string $reason = null): void
    {
        $row = ContractProduct::withTrashed()->where('product_id', $productId)->lockForWrite()->first();

        if ($row === null) {
            $row = new ContractProduct;
            $row->product_id = $productId;
            $row->changeReason = $reason;
            $row->save();
        } elseif ($row->trashed()) {
            $row->changeReason = $reason;
            $row->restore();
        }
    }

    /**
     * Adds a variant to the contract, restoring a removed row instead of inserting a duplicate. Its
     * price was deleted on removal, so a restored variant starts with none, like a new one; any
     * stray price is cleared so it can never come back stale. Call inside the contract.
     */
    private function sellVariant(int $productId, int $variantId, ?string $reason = null): void
    {
        $selection = ContractProductVariant::withTrashed()->where('product_variant_id', $variantId)->lockForWrite()->first();

        if ($selection === null) {
            $selection = new ContractProductVariant;
            $selection->changeReason = $reason;
            $selection->forceFill(['product_id' => $productId, 'product_variant_id' => $variantId])->save();

            return;
        }

        if (! $selection->trashed()) {
            return;
        }

        if ((int) $selection->product_id !== $productId) {
            throw new ContractMismatch('A chosen variant does not belong to that product.');
        }

        $this->deletePrices($variantId, $reason);
        $selection->changeReason = $reason;
        $selection->restore();
    }

    private function deletePrices(int $variantId, ?string $reason = null): void
    {
        foreach (Price::query()->where('priceable_type', ProductVariant::morphName())->where('priceable_id', $variantId)->get() as $price) {
            $price->changeReason = $reason;
            $price->delete();
        }
    }

    private function removeVariant(ContractProductVariant $selection, ?string $reason = null): void
    {
        $this->deletePrices($selection->product_variant_id, $reason);
        $selection->changeReason = $reason;
        $selection->delete();
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inContract(Contract $contract, \Closure $work, bool $lock = false): mixed
    {
        return DB::transaction(function () use ($contract, $work, $lock): mixed {
            $query = StaffContracts::query()->whereKey($contract->getKey());
            $fresh = ($lock ? $query->lockForWrite() : $query)->firstOrFail();

            return $this->context->run($fresh, function () use ($work): mixed {
                Catalogue::requireContract();

                return $work();
            });
        });
    }
}
