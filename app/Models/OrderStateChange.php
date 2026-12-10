<?php

namespace App\Models;

use App\Enums\OrderState;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One add-only line in an order's history: from, to, who and why. The database refuses any
 * change or removal, and so does this model.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property OrderState $from_state
 * @property OrderState $to_state
 * @property string $actor_type staff|client|system
 * @property int|null $actor_id
 * @property string|null $actor_label
 * @property string|null $reason
 * @property Carbon $created_at
 */
class OrderStateChange extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['from_state' => OrderState::class, 'to_state' => OrderState::class];
    }

    protected function guardWrite(): void
    {
        throw new LogicException('Order state changes are add-only.');
    }
}
