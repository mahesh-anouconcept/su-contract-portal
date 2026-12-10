<?php

namespace App\Models;

use App\Auth\StaffPermissions;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\Concerns\AuditedWrites;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Permission\Models\Permission as SpatiePermission;

/**
 * A stored staff permission. Only names in the staff permission registry can be stored, and never
 * a reserved ability: Spatie's Gate::before grants any ability a stored permission names, so a
 * stored `restore.any` would skip its step-up rules.
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 */
class Permission extends SpatiePermission implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @var list<string> */
    protected $fillable = ['name', 'guard_name'];

    protected static function booted(): void
    {
        static::saving(static function (Permission $permission): void {
            if (in_array($permission->name, LunarPanelServiceProvider::RESERVED_ABILITIES, true)) {
                throw new LogicException("The permission name {$permission->name} is reserved.");
            }

            if ($permission->guard_name !== Role::GUARD || ! in_array($permission->name, StaffPermissions::names(), true)) {
                throw new LogicException("{$permission->name} is not a staff permission in the registry.");
            }
        });
    }

    /**
     * Staff permissions are global: audit rows carry no contract.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }
}
