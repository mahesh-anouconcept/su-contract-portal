<?php

namespace App\Filament\Client\Resources\Roles\Pages;

use App\Filament\Client\Resources\Roles\ClientRoleResource;
use Filament\Resources\Pages\ManageRecords;

class ManageClientRoles extends ManageRecords
{
    protected static string $resource = ClientRoleResource::class;

    protected ?string $subheading = 'The roles people in your organisation can hold, and what each allows.';

    protected function getHeaderActions(): array
    {
        return [ClientRoleResource::createAction()];
    }
}
