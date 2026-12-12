<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One bulk order: the batch the orders of one "order for several people" submit belong to. Written
 * only by App\Orders\BulkOrders. The whole batch shares one comment thread.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $placed_by_membership_id
 * @property string $batch_key
 * @property Carbon $created_at
 */
class OrderBatch extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** @return BelongsTo<Membership, $this> */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'placed_by_membership_id');
    }
}
