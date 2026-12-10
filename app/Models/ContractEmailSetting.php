<?php

namespace App\Models;

use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One contract's switch for one email that can be turned off. No row means "on".
 *
 * @property int $id
 * @property int $contract_id
 * @property string $email_key
 * @property bool $enabled
 */
class ContractEmailSetting extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = ['email_key', 'enabled'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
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
