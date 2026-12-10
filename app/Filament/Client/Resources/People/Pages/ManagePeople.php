<?php

namespace App\Filament\Client\Resources\People\Pages;

use App\Filament\Client\Resources\People\PeopleResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePeople extends ManageRecords
{
    protected static string $resource = PeopleResource::class;

    protected ?string $subheading = 'The people in your part of the organisation, below your own role.';

    protected function getHeaderActions(): array
    {
        return [PeopleResource::remindAction(), PeopleResource::inviteAction()];
    }
}
