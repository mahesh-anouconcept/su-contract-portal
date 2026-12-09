<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * An invitation for a Southern Uniforms staff member to set their password. Staff are global,
 * so invitations carry no contract. Only the token's sha256 hash is stored, and it is never audited.
 * Written only by App\Auth\StaffInvitations.
 *
 * @property int $id
 * @property int $staff_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $revoked_at
 * @property int|null $created_by
 */
class StaffInvitation extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    public const LIFETIME_HOURS = 72;

    /** @var list<string> */
    protected $fillable = ['staff_id', 'token_hash', 'expires_at', 'created_by'];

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

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * Not used and not revoked (it may still have expired). At most one per invitee.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Staff are global: audit rows carry no contract.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }
}
