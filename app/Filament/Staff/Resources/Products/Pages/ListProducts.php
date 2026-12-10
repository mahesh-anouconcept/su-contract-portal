<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Staff\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected ?string $subheading = 'Products every contract can be given. Choose what each contract sells on the Contract catalogue screen.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New product')];
    }
}
