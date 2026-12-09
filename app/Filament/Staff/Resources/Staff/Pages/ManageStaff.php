<?php

namespace App\Filament\Staff\Resources\Staff\Pages;

use App\Filament\Staff\Resources\Staff\StaffResource;
use Filament\Resources\Pages\ManageRecords;

class ManageStaff extends ManageRecords
{
    protected static string $resource = StaffResource::class;

    protected ?string $subheading = 'Southern Uniforms staff who can sign in here, and what they can do.';

    protected function getHeaderActions(): array
    {
        return [StaffResource::inviteAction()];
    }
}
