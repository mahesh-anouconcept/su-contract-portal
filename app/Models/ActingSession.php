<?php

namespace App\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One session in which a staff member acts for a client person (Redesign R7). Written only by
 * App\Auth\ActingOnBehalf. After it is created, only the end fields may change.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $staff_id
 * @property int $user_id
 * @property int $membership_id
 * @property string $reason
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 */
class ActingSession extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract {
        BelongsToContract::guardWrite as private guardContractWrite;
    }

    protected $table = 'act_on_behalf_sessions';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    protected function guardWrite(): void
    {
        if ($this->exists && ($this->isDirty(['staff_id', 'user_id', 'membership_id', 'reason', 'started_at', 'expires_at'])
            || $this->getOriginal('ended_at') !== null)) {
            throw new ContractMismatch('An acting session keeps its staff member, person, reason and times, and is closed once.');
        }

        $this->guardContractWrite();
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
