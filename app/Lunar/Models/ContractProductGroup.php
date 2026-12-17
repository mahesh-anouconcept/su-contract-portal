<?php

namespace App\Lunar\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One of a contract's own product groups (for example Tops). It belongs to the contract, never to the global product. Written only
 * through App\Lunar\Staff\ContractProductGroups.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $name
 * @property int $position
 */
final class ContractProductGroup extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
