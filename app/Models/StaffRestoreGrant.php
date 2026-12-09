<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lets one staff member pass the `restore.any` gate without being a super admin. Created and
 * revoked only by App\Auth\RestoreGrants (super admins, with a fresh one-time code). At most one
 * active grant per person (partial unique index).
 *
 * @property int $id
 * @property int $staff_id
 * @property int $granted_by
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 */
class StaffRestoreGrant extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @var list<string> */
    protected $fillable = ['staff_id', 'granted_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    /**
     * Staff are global: audit rows carry no contract.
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
