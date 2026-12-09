<?php

namespace App\Models;

use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Database\Factories\ClientRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A role inside one contract (a branch admin, a user, or one the main admin built). Its
 * permissions only take effect within the contract's ceiling, checked each time they are used.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $name
 * @property int $level
 * @property list<string> $permissions
 */
class ClientRole extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<ClientRoleFactory> */
    use HasFactory;

    /** The main admin's level: above every role, which ranges 1-99. */
    public const MAIN_ADMIN_LEVEL = 100;

    /** @var list<string> */
    protected $fillable = ['name', 'level', 'permissions'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'permissions' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
