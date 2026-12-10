<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One contract a limited staff member may see. Written only by App\Auth\StaffContractGrants (the
 * super admin). Staff are global, so the audit rows carry no contract.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $contract_id
 * @property int|null $granted_by
 */
class StaffContractAccess extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    protected $table = 'staff_contract_access';

    /** @var list<string> */
    protected $fillable = ['staff_id', 'contract_id', 'granted_by'];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }
}
