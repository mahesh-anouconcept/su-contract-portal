<?php

namespace App\Models;

use App\Enums\ContractStatus;
use App\Models\Concerns\AuditedWrites;
use App\Models\Concerns\RefusesDeletion;
use App\Support\ContractSlug;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Archived (Task 19), never deleted: orders, versions and audit rows depend on contracts.
 *
 * @property int $id
 * @property string $name
 * @property string $slug The readable key in staff web addresses; set once on create, stable on rename
 * @property string|null $client_name The client's name, kept from the Client details block (never mass-assigned)
 * @property ContractStatus $status
 * @property Carbon|null $ends_on
 * @property string|null $brand_name
 * @property string|null $brand_primary
 * @property string|null $brand_accent
 * @property string|null $brand_logo_path
 * @property string|null $help_name
 * @property string|null $help_email
 * @property string|null $help_phone
 * @property string|null $entry_key The random key in the branded sign-in address (task 7B)
 * @property string|null $archived_from The status before archiving; comes back on archive restore
 * @property Carbon|null $archived_at
 */
class Contract extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    use RefusesDeletion;

    /** @var list<string> */
    protected $fillable = ['name', 'status', 'ends_on'];

    protected static function booted(): void
    {
        static::creating(function (Contract $contract): void {
            // A database mid-upgrade (older migrations) has no slug column yet; the migration back-fills it.
            if (blank($contract->getAttribute('slug')) && Schema::hasColumn($contract->getTable(), 'slug')) {
                $contract->setAttribute('slug', ContractSlug::make((string) $contract->name, fn (string $slug): bool => static::query()->where('slug', $slug)->exists()));
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ContractStatus::class,
            'ends_on' => 'date',
            'archived_at' => 'datetime',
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
