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
 * A client admin's request to change someone's allowance, which Southern Uniforms staff approve
 * (posting the adjustment) or decline. With an order line, it also records the client's approval
 * to cover that paid item. Written only through AllowanceRequests.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $membership_id
 * @property int $allowance_group_id
 * @property int $quantity
 * @property string $reason
 * @property int|null $order_line_id
 * @property int $requested_by_membership_id
 * @property string $status pending|approved|declined
 * @property int|null $decided_by_staff_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 */
class AllowanceAdjustmentRequest extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<Membership, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'requested_by_membership_id');
    }

    /** @return BelongsTo<AllowanceGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AllowanceGroup::class, 'allowance_group_id');
    }
}
