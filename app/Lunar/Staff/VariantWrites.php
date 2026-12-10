<?php

namespace App\Lunar\Staff;

use App\Audit\LinkAudit;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\TaxClass;

/**
 * The only way staff create, edit and archive variants. Stock is not set here: see StockWrites.
 * Each call checks the permission, validates, and writes in one transaction with its audit rows
 * (the variant's own, and one for its option-value link).
 */
final class VariantWrites
{
    use ActsAsStaff;

    /** @param  array<string, mixed>  $data  sku, option_value_ids */
    public function create(Product $product, array $data): ProductVariant
    {
        $this->actor('Create:ProductVariant');
        $clean = $this->validated($data, $this->rules(null));

        return DB::transaction(function () use ($product, $clean): ProductVariant {
            $product = Product::query()->whereKey($product->getKey())->lockForUpdate()->firstOrFail();
            $taxClass = TaxClass::query()->where('default', true)->first()
                ?? throw ValidationException::withMessages(['sku' => 'Set up a default tax class before adding variants.']);

            $variant = new ProductVariant;
            $variant->fill(['sku' => $clean['sku']]);
            $variant->forceFill(['product_id' => $product->getKey(), 'tax_class_id' => $taxClass->getKey(), 'unit_quantity' => 1, 'shippable' => true])->save();
            $this->syncOptionValues($variant, $clean['option_value_ids'] ?? []);

            return $variant;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(ProductVariant $variant, array $data): ProductVariant
    {
        $this->actor('Update:ProductVariant');
        $clean = $this->validated($data, $this->rules($variant->getKey()));

        return DB::transaction(function () use ($variant, $clean): ProductVariant {
            $variant = ProductVariant::query()->whereKey($variant->getKey())->lockForUpdate()->firstOrFail();
            $variant->fill(['sku' => $clean['sku']])->save();
            $this->syncOptionValues($variant, $clean['option_value_ids'] ?? []);

            return $variant;
        });
    }

    /** Archive (soft delete): contracts stop selling it at once; its prices and links stay. */
    public function archive(ProductVariant $variant): void
    {
        $this->actor('Delete:ProductVariant');

        DB::transaction(function () use ($variant): void {
            ProductVariant::query()->whereKey($variant->getKey())->lockForUpdate()->firstOrFail()->delete();
        });
    }

    /** @return array<string, mixed> */
    private function rules(?int $ignore): array
    {
        return [
            'sku' => ['required', 'string', 'max:255', Rule::unique((new ProductVariant)->getTable(), 'sku')->ignore($ignore)->whereNull('deleted_at')],
            'option_value_ids' => ['nullable', 'array'],
            'option_value_ids.*' => ['integer', Rule::exists((new ProductOptionValue)->getTable(), 'id')],
        ];
    }

    /** @param  list<int>  $ids */
    private function syncOptionValues(ProductVariant $variant, array $ids): void
    {
        $before = $variant->values()->pluck((new ProductOptionValue)->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all();
        $after = array_values(array_unique(array_map('intval', $ids)));

        if (array_diff($before, $after) === [] && array_diff($after, $before) === []) {
            return;
        }

        $variant->values()->sync($after);
        LinkAudit::record($variant, 'option_values_changed', 'option_value_ids', $before, $after);
    }
}
