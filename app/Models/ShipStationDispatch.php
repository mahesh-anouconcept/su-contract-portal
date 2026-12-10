<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One order sent (or waiting to be sent) to ShipStation. The order key is SU-{order}-{batch};
 * sending it again updates the same ShipStation order. Written only by App\Shipping\ShipStationOrders.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $batch
 * @property string $order_key
 * @property int|null $shipstation_order_id
 * @property string|null $store_id
 * @property string $status pending, sent or failed
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonImmutable|null $sent_at
 */
class ShipStationDispatch extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** @var string */
    protected $table = 'shipstation_dispatches';

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'pending', 'attempts' => 0, 'batch' => 1];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'batch' => 'integer',
            'shipstation_order_id' => 'integer',
            'attempts' => 'integer',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public static function keyFor(int $orderId, int $batch): string
    {
        return "SU-{$orderId}-{$batch}";
    }
}
