<?php

namespace App\Models;

use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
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
 * @property bool $held_until_publish
 */
class UserInvitation extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable;
    use BelongsToContract;
    use RecycleBinRecord;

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
            'held_until_publish' => 'boolean',
        ];
    }

    public static function recycleTypeLabel(): string
    {
        return 'Invitation';
    }

    public function recycleLabel(): string
    {
        return "Invitation #{$this->id}";
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [$this->membership()->withTrashed()->first()];
    }

    /** An invitation never comes back open: it is revoked, and a new one is sent if needed. */
    public function prepareRestore(): void
    {
        if ($this->used_at === null && $this->revoked_at === null) {
            $this->forceFill(['revoked_at' => now()]);
        }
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

    /**
     * Open and released: the only invitations whose link works. A held one has no link yet.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at')->where('held_until_publish', false);
    }

    /** @param  Builder<self>  $query */
    public function scopeHeld(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at')->where('held_until_publish', true);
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
