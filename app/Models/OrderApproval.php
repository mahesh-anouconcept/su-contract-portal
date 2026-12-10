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
 * One approval step of an order. Written only by App\Orders\OrderApprovals, which checks that the
 * right kind of person decides it. The database also refuses a step decided by the wrong kind.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $round
 * @property int $step 1 or 2
 * @property string $kind su|client_admin
 * @property string $decision pending|approved|rejected|closed
 * @property int|null $decided_by_membership_id
 * @property int|null $decided_by_staff_id
 * @property Carbon|null $decided_at
 * @property string|null $reason
 * @property Carbon $expires_at
 */
class OrderApproval extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const SU = 'su';

    public const CLIENT_ADMIN = 'client_admin';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** The order ended while the step was still open; nobody decided it. */
    public const CLOSED = 'closed';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Membership, $this> */
    public function decidedByMember(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'decided_by_membership_id');
    }
}
