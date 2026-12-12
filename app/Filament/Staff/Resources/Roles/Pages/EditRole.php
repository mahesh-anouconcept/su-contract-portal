<?php

namespace App\Filament\Staff\Resources\Roles\Pages;

use App\Auth\StaffPermissions;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Filament\Staff\Resources\Roles\RoleResource;
use App\Models\Role;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/** Shield's edit page, saving through the audited StaffRoles action. No delete here: the list has it. */
class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        $held = $record instanceof Role ? $record->permissions()->pluck('name')->all() : [];

        foreach (StaffPermissions::areas() as $area => $definition) {
            $data[RoleResource::areaField($area)] = array_values(array_intersect(array_keys($definition['permissions']), $held));
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof Role) {
            abort(404);
        }

        if (! RoleResource::confirmActOnBehalfCode($record, $data)) {
            throw new Halt;
        }

        try {
            return app(StaffRoles::class)->saveRole($record, (string) $data['name'], $data['description'] ?? null, RoleResource::chosenPermissions($data), RoleResource::actor());
        } catch (StaffRoleRefused|AuthorizationException $refused) {
            Notification::make()->danger()->title('Role not saved')->body($refused->getMessage())->persistent()->send();
            throw new Halt;
        }
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Role saved';
    }
}
