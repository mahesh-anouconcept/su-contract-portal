<?php

namespace App\Models;

use App\Allowances\Periods;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One person's allowance for one group in their contract, with the current period. The row is the
 * lock target for every balance check and posting. It has no balance column: the balance is the
 * sum of its entries. It belongs to the person (membership), not their branch, so it moves with
 * them. Written only through the Allowances services.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $membership_id
 * @property int $allowance_group_id
 * @property Carbon $period_start
 * @property Carbon $period_end the first day of the next period
 */
class AllowanceAccount extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** Does this account's allowance never reset (no end date)? */
    public function neverResets(): bool
    {
        return $this->period_end->format('Y-m-d') === Periods::NEVER;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date'];
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<AllowanceGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AllowanceGroup::class, 'allowance_group_id');
    }

    /** @return HasMany<AllowanceEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(AllowanceEntry::class);
    }
}
