<?php

namespace App\Lunar\Staff;

use App\Audit\LinkAudit;
use App\Lunar\Models\Product;
use Illuminate\Support\Collection as Bag;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Collection;
use Lunar\Models\ProductType;

/**
 * The only way staff create, edit and archive products. Each call checks the permission, validates,
 * and writes inside one transaction with its audit rows (the product's own, and one for the
 * product-to-collection link). Nothing is half-saved: a failed audit rolls the change back.
 */
final class ProductWrites
{
    use ActsAsStaff;

    public const STATUSES = ['draft', 'published'];

    /** @param  array<string, mixed>  $data  name, description, status, product_type_id, collection_ids */
    public function create(array $data): Product
    {
        $this->actor('Create:Product');
        $clean = $this->validated($data, $this->rules());

        return DB::transaction(function () use ($clean): Product {
            $product = new Product;
            $product->fill(['status' => $clean['status'], 'product_type_id' => $clean['product_type_id']]);
            $product->attribute_data = $this->attributes(collect(), $clean);
            $product->save();
            $this->syncCollections($product, $clean['collection_ids'] ?? []);

            return $product;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Product $product, array $data): Product
    {
        $this->actor('Update:Product');
        $clean = $this->validated($data, $this->rules());

        return DB::transaction(function () use ($product, $clean): Product {
            $product = Product::query()->whereKey($product->getKey())->lockForWrite()->firstOrFail();
            $product->fill(['status' => $clean['status'], 'product_type_id' => $clean['product_type_id']]);
            $product->attribute_data = $this->attributes($product->attribute_data ?? collect(), $clean);
            $product->save();
            $this->syncCollections($product, $clean['collection_ids'] ?? []);

            return $product;
        });
    }

    /**
     * Replace the groups (Lunar collections) the product is in. The link change is audited.
     *
     * @param  list<int>  $collectionIds
     */
    public function setCollections(Product $product, array $collectionIds): void
    {
        $this->actor('Update:Product');
        $clean = $this->validated(['collection_ids' => $collectionIds], [
            'collection_ids' => ['present', 'array', 'max:100'],
            'collection_ids.*' => ['integer', Rule::exists((new Collection)->getTable(), 'id')],
        ]);

        DB::transaction(function () use ($product, $clean): void {
            $product = Product::query()->whereKey($product->getKey())->lockForWrite()->firstOrFail();
            $this->syncCollections($product, $clean['collection_ids']);
        });
    }

    /** Archive (soft delete). Contracts stop seeing the product at once; its rows and links stay. */
    public function archive(Product $product): void
    {
        $this->actor('Delete:Product');

        DB::transaction(function () use ($product): void {
            Product::query()->whereKey($product->getKey())->lockForWrite()->firstOrFail()->delete();
        });
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'product_type_id' => ['required', 'integer', Rule::exists((new ProductType)->getTable(), 'id')],
            'collection_ids' => ['nullable', 'array'],
            'collection_ids.*' => ['integer', Rule::exists((new Collection)->getTable(), 'id')],
        ];
    }

    /**
     * @param  Bag<string, mixed>  $existing
     * @param  array<string, mixed>  $clean
     * @return Bag<string, mixed>
     */
    private function attributes(Bag $existing, array $clean): Bag
    {
        $locale = app()->getLocale();

        return $existing
            ->put('name', new TranslatedText(collect([$locale => new Text($clean['name'])])))
            ->put('description', new TranslatedText(collect([$locale => new Text($clean['description'] ?? '')])));
    }

    /** @param  list<int>  $ids */
    private function syncCollections(Product $product, array $ids): void
    {
        $before = $product->collections()->pluck((new Collection)->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all();
        $after = array_values(array_unique(array_map('intval', $ids)));

        if (array_diff($before, $after) === [] && array_diff($after, $before) === []) {
            return;
        }

        $product->collections()->sync($after);
        LinkAudit::record($product, 'collections_changed', 'collection_ids', $before, $after);
    }
}
