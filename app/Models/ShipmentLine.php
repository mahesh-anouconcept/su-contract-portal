<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The units of one order line in one shipment (one row per shipment and line). An order line's
 * `shipped` count is the sum of these rows, recalculated, never added to.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $shipment_id
 * @property int $order_line_id
 * @property int $quantity
 */
class ShipmentLine extends Model implements AuditableContract, ContractOwned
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
        return ['quantity' => 'integer'];
    }
}
