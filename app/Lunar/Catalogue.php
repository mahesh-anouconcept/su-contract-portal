<?php

namespace App\Lunar;

use App\Enums\ContractStatus;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Lunar\Models\ProductVariant;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Lunar\Models\Currency;
use Lunar\Models\Product;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** For trusted callers with an already resolved contract. HTTP entry points stay closed in Phase A. */
final class Catalogue
{
    public static function requireContract(): void
    {
        $contract = app(ContractContext::class)->contract();

        if (! $contract->exists || ! Contract::query()->whereKey($contract->getKey())
            ->where('status', '<>', ContractStatus::Archived)->exists()) {
            throw (new ModelNotFoundException)->setModel(Contract::class);
        }
    }

    /** @return list<array{id: int, name: ?string}> */
    public function products(string $search = ''): array
    {
        return $this->search($this->publishedProducts(), $search)->orderBy('id')->get()->map($this->productFields(...))->values()->all();
    }

    /**
     * The published products this contract sells, with every column, for the storefront to page
     * through. Another contract's product is never in it.
     *
     * @return Builder<Product>
     */
    public function browse(string $search = ''): Builder
    {
        return $this->search($this->publishedProducts(all: true), $search);
    }

    /**
     * The variants this contract selected, with every column.
     *
     * @return Builder<ProductVariant>
     */
    public function selectedVariantsQuery(): Builder
    {
        return $this->selectedVariants(all: true);
    }

    /**
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    private function search(Builder $products, string $search): Builder
    {
        $search = trim($search);

        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $products->where(function (Builder $query) use ($pattern): void {
                $query->whereLike('attribute_data->name->value->'.app()->getLocale(), $pattern)
                    ->orWhereIn('id', $this->selectedVariants()->whereLike('sku', $pattern)->select('product_id')->toBase());
            });
        }

        return $products;
    }

    /** @return array{id: int, name: ?string} */
    public function product(int $id): array
    {
        return $this->productFields($this->publishedProducts()->findOrFail($id));
    }

    /** @return list<array{id: int, sku: ?string}> */
    public function variants(int $productId): array
    {
        $this->publishedProducts()->findOrFail($productId);

        return $this->selectedVariants()->where('product_id', $productId)->orderBy('id')
            ->get()->map($this->variantFields(...))->values()->all();
    }

    /** @return array{id: int, sku: ?string} */
    public function variant(int $id): array
    {
        return $this->variantFields($this->selectedVariants()->findOrFail($id));
    }

    /** @return array{id: int, name: string, mime_type: ?string} */
    public function media(int $productId, int $mediaId): array
    {
        return $this->mediaFields($this->visibleMedia($productId)->findOrFail($mediaId));
    }

    /**
     * The product's images the contract may see, in display order: those not tied to a variant,
     * and those tied to a variant the contract selected.
     *
     * @return list<array{id: int, name: string, mime_type: ?string}>
     */
    public function mediaOf(int $productId): array
    {
        return $this->visibleMedia($productId)->orderBy('order_column')->orderBy('id')->get()->map($this->mediaFields(...))->values()->all();
    }

    /** @return Builder<Media> */
    private function visibleMedia(int $productId): Builder
    {
        $product = $this->publishedProducts()->findOrFail($productId);
        $assignments = DB::table('lunar_media_product_variant')->whereColumn('media_id', 'media.id');

        return Media::query()->whereMorphedTo('model', $product)
            ->where('collection_name', config('lunar.media.collection'))
            ->where(function (Builder $query) use ($assignments, $productId): void {
                $selected = $this->selectedVariants()->where('product_id', $productId)->select('id')->toBase();
                $query->whereNotExists(clone $assignments)
                    ->orWhereExists($assignments->whereIn('product_variant_id', $selected));
            });
    }

    /** @return array{id: int, name: string, mime_type: ?string} */
    private function mediaFields(Media $media): array
    {
        return ['id' => $media->id, 'name' => $media->name, 'mime_type' => $media->mime_type];
    }

    public function unitPrice(int $variantId): ?int
    {
        $price = $this->price($variantId);

        return $price === null ? null : (int) $price->getRawOriginal('price');
    }

    /** The contract group's AUD single-unit price row for a selected variant, or null if it has none. */
    public function price(int $variantId): ?Price
    {
        return $this->priceRow($this->selectedVariants()->findOrFail($variantId));
    }

    /** The contract group's AUD single-unit price row for a variant, whatever its product's status (staff screens). */
    public function priceRow(ProductVariant $variant): ?Price
    {
        return $this->audPrices()->where('priceable_type', $variant->getMorphClass())->where('priceable_id', $variant->id)->first();
    }

    /**
     * Every contract single-unit AUD price in cents, by variant id (staff screens).
     *
     * @return array<int, int>
     */
    public function unitPricesByVariant(): array
    {
        return $this->audPrices()->where('priceable_type', ProductVariant::morphName())->get()
            ->mapWithKeys(fn (Price $price): array => [(int) $price->priceable_id => (int) $price->getRawOriginal('price')])->all();
    }

    /** @return Builder<Price> */
    private function audPrices(): Builder
    {
        self::requireContract();

        return Price::query()
            ->whereIn('customer_group_id', CustomerGroup::query()->select('id')->toBase())
            ->whereIn('currency_id', Currency::query()->where('code', 'AUD')->where('decimal_places', 2)->select('id')->toBase())
            ->where('min_quantity', 1);
    }

    /** @return Builder<Product> */
    private function publishedProducts(bool $all = false): Builder
    {
        self::requireContract();

        $products = Product::query()->where('status', 'published')
            ->whereIn('id', ContractProduct::query()->select('product_id')->toBase());

        return $all ? $products : $products->select(['id', 'attribute_data']);
    }

    /** @return Builder<ProductVariant> */
    private function selectedVariants(bool $all = false): Builder
    {
        $variants = ProductVariant::query()
            ->whereIn('product_id', $this->publishedProducts()->select('id')->toBase())
            ->whereIn('id', ContractProductVariant::query()->select('product_variant_id')->toBase());

        return $all ? $variants : $variants->select(['id', 'sku', 'product_id']);
    }

    /** @return array{id: int, name: ?string} */
    private function productFields(Product $product): array
    {
        /** @var ?string $name */
        $name = $product->translateAttribute('name');

        return ['id' => $product->id, 'name' => $name];
    }

    /** @return array{id: int, sku: ?string} */
    private function variantFields(ProductVariant $variant): array
    {
        return ['id' => $variant->id, 'sku' => $variant->sku];
    }
}
