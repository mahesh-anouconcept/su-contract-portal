<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Outcome;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Lunar\Models\Product;
use App\Lunar\Staff\ProductWrites;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Lunar\Models\Collection;

/** Saves through the audited ProductWrites action. Archive is a button on the product list. */
class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);

        return [
            'name' => (string) $product->translateAttribute('name'),
            'description' => (string) $product->translateAttribute('description'),
            'status' => $product->status,
            'product_type_id' => $product->product_type_id,
            'collection_ids' => $product->collections()->pluck((new Collection)->getQualifiedKeyName())->all(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Product, 404);

        return Outcome::saving(fn (): Model => app(ProductWrites::class)->update($record, $data), 'Product not saved');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Product saved';
    }
}
