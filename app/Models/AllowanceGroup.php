<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * What an allowance counts, for example "Tops" or "Pants", with the contract products that count
 * against it. Written only through AllowanceRules.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $name
 */
class AllowanceGroup extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** @return HasMany<AllowanceGroupProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(AllowanceGroupProduct::class);
    }

    /** @return HasMany<AllowanceRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(AllowanceRule::class);
    }
}
