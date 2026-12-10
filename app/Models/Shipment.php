<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One ShipStation shipment of an order. The ShipStation shipment id is unique, so a shipment seen
 * twice is one row. A `skipped` shipment (an unknown line, too many units, units already cancelled)
 * is kept so staff see it, and changes no count. Written only by App\Shipping\ShipmentSync.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $shipstation_shipment_id
 * @property string|null $carrier_code
 * @property string|null $tracking_number
 * @property CarbonImmutable|null $ship_date
 * @property string $status applied or skipped
 * @property string|null $problem
 * @property CarbonImmutable|null $voided_at
 */
class Shipment extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const APPLIED = 'applied';

    public const SKIPPED = 'skipped';

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'applied'];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'shipstation_shipment_id' => 'integer',
            'ship_date' => 'immutable_date',
            'voided_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<ShipmentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShipmentLine::class);
    }
}
