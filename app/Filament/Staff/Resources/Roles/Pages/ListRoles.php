<?php

namespace App\Filament\Staff\Resources\Roles\Pages;

use App\Filament\Staff\Resources\Roles\RoleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRoles extends ListRecords
{
    protected static string $resource = RoleResource::class;

    protected ?string $subheading = 'What each role allows. Give roles to people on the Staff screen.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New role')];
    }
}
