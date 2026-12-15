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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * @property Carbon|null $ended_at When the status last became Ended (G2); cleared when it leaves Ended
 * @property string|null $ended_reason 'staff' (End now) or 'date' (the live version's end date passed)
 * @property string|null $brand_name
 * @property string|null $brand_welcome_heading
 * @property string|null $brand_welcome_message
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
    use AuditedWrites {
        save as private saveAudited;
    }

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    use RefusesDeletion;

    /** @var list<string> */
    protected $fillable = ['name', 'status'];

    protected static function booted(): void
    {
        static::creating(function (Contract $contract): void {
            // A database mid-upgrade (older migrations) has no slug column yet; the migration back-fills it.
            if (blank($contract->getAttribute('slug')) && Schema::hasColumn($contract->getTable(), 'slug')) {
                $contract->setAttribute('slug', ContractSlug::make((string) $contract->name, fn (string $slug): bool => static::query()->where('slug', $slug)->exists()));
            }
        });
    }

    /**
     * Two contracts made at the same moment can pick the same slug; the unique index refuses the second.
     * It is retried once with the next free suffix, instead of failing the request.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        try {
            // A nested transaction is a savepoint, so a lost slug race does not abort an outer PostgreSQL transaction.
            return DB::transaction(fn (): bool => $this->saveAudited($options));
        } catch (UniqueConstraintViolationException $e) {
            if ($this->exists || ! str_contains($e->getMessage(), 'contracts_slug_unique')) {
                throw $e;
            }

            $lost = (string) $this->getAttribute('slug');
            $this->setAttribute('slug', ContractSlug::make((string) $this->name, fn (string $slug): bool => $slug === $lost || static::query()->where('slug', $slug)->exists()));

            return DB::transaction(fn (): bool => $this->saveAudited($options));
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ContractStatus::class,
            'ended_at' => 'datetime',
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
