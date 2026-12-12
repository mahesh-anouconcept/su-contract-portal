<?php

namespace App\Filament\Staff\Resources\Roles\Pages;

use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Filament\Staff\Resources\Roles\RoleResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/** Shield's create page, saving through the audited StaffRoles action. */
class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        if (! RoleResource::confirmActOnBehalfCode(null, $data)) {
            throw new Halt;
        }

        try {
            return app(StaffRoles::class)->saveRole(null, (string) $data['name'], $data['description'] ?? null, RoleResource::chosenPermissions($data), RoleResource::actor());
        } catch (StaffRoleRefused|AuthorizationException $refused) {
            Notification::make()->danger()->title('Role not saved')->body($refused->getMessage())->persistent()->send();
            throw new Halt;
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Role created';
    }
}
