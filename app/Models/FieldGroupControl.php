<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The controls of one field group of one contract: who made it, and whether it is locked, disabled or optional. Written only by
 * App\ContractEngine\Components\FieldGroupControls. Every change is audited with the values before and after.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $group_key
 * @property string|null $component
 * @property bool $locked
 * @property int|null $locked_by
 * @property bool $disabled
 * @property bool $optional
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class FieldGroupControl extends Model implements AuditableContract, ContractOwned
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
        return ['locked' => 'boolean', 'disabled' => 'boolean', 'optional' => 'boolean'];
    }
}
