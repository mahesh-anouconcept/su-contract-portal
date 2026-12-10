<?php

namespace App\Models;

use App\Enums\ContractStatus;
use LogicException;
use App\Models\Concerns\AuditedWrites;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property int $id
 * @property string $name
 * @property ContractStatus $status
 * @property Carbon|null $ends_on
 * @property string|null $archived_from The status before archiving; comes back on archive restore
 * @property Carbon|null $archived_at
 * @property list<string>|null $client_ceiling The published client permission ceiling (task 8 sets it; never mass-assigned)
 */
class Contract extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    /** Contracts are archived (Task 19), never deleted: orders, versions and audit rows depend on them. */
    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Contracts are archived, never deleted.'));
    }

    /** @var list<string> */
    protected $fillable = ['name', 'status', 'ends_on'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ContractStatus::class,
            'ends_on' => 'date',
            'archived_at' => 'datetime',
            'client_ceiling' => 'array',
        ];
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * A contract's own audit rows belong to that contract.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) $this->getKey();

        return $data;
    }
}
