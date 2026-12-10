<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Outcome;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Lunar\Staff\ProductWrites;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** Saves through the audited ProductWrites action. */
class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        return Outcome::saving(fn (): Model => app(ProductWrites::class)->create($data), 'Product not saved');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Product saved';
    }
}
