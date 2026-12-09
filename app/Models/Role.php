<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Lunar\Admin\Models\Staff;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * A Southern Uniforms staff role (`staff` guard), made from permission checkboxes. Its own
 * columns are audited by OwenIt; its permission set and its holders change only through
 * App\Auth\StaffRoles, which writes one audit row per change.
 *
 * `super_admin` is a normal role that holds every permission: nothing bypasses the checks.
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property string|null $description
 */
class Role extends SpatieRole implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    public const SUPER_ADMIN = 'super_admin';

    public const GUARD = 'staff';

    /** @var list<string> */
    protected $fillable = ['name', 'guard_name', 'description'];

    /**
     * The staff holding this role. Spatie picks the holder model from the role's guard, which
     * is unknown on a fresh instance (withCount), so it is fixed here: staff roles hold staff.
     *
     * @return MorphToMany<Staff, $this>
     */
    public function users(): MorphToMany
    {
        return $this->morphedByMany(
            Staff::class,
            'model',
            config('permission.table_names.model_has_roles'),
            app(PermissionRegistrar::class)->pivotRole,
            config('permission.column_names.model_morph_key'),
        );
    }

    public function isSuperAdmin(): bool
    {
        return $this->name === self::SUPER_ADMIN;
    }

    /**
     * Staff roles are global: audit rows carry no contract.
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
