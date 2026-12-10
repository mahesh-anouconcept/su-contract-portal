<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A card refund waiting to be sent to Stripe (task 14 sends it, using this row's id as the
 * idempotency key). Written only by App\Orders\RefundRequests, in the same transaction as the
 * state change that caused it, so a crash can never lose one.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $order_line_id
 * @property string $cause what triggered it, for example "exit:rejected"
 * @property int $amount_cents
 * @property string $status pending|sent|done|failed
 */
class RefundRequest extends Model implements AuditableContract, ContractOwned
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
        return ['amount_cents' => 'integer'];
    }
}
