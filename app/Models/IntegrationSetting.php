<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One integration credential or option, for example `stripe.secret_key`. Global: not owned by a
 * contract. Written only by App\Settings\ManageIntegrations (super admin, fresh one-time code).
 *
 * A secret is stored encrypted in `secret` and is never part of an audit row: the audit holds
 * `secret_set` and `secret_version` (which goes up with every change) instead.
 *
 * @property int $id
 * @property string $key
 * @property string|null $value a plain option, or a public key
 * @property string|null $secret
 * @property bool $secret_set
 * @property int $secret_version
 */
class IntegrationSetting extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @var list<string> */
    protected $fillable = [];

    /** @var list<string> */
    protected $hidden = ['secret'];

    /** @var list<string> */
    protected $auditExclude = ['secret'];

    /** @var array<string, mixed> */
    protected $attributes = ['secret_set' => false, 'secret_version' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'secret_set' => 'boolean', 'secret_version' => 'integer'];
    }

    /**
     * Global setting: audit rows carry no contract.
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
