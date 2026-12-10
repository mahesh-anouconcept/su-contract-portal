<?php

namespace App\Models;

use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * An invitation for a client person to set their password, issued only for an existing
 * membership. Only the token's hash is stored, and it is never audited.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $membership_id
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $revoked_at
 */
class UserInvitation extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    public const LIFETIME_HOURS = 72;

    /** @var list<string> */
    protected $fillable = [];

    /** @var list<string> */
    protected $auditExclude = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
