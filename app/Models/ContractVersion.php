<?php

namespace App\Models;

use App\Enums\AllowanceMode;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Lunar\Admin\Models\Staff;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A published contract, frozen. Only App\ContractEngine\ContractVersions creates one; once
 * written it never changes and is never deleted (the database refuses it too). Orders keep the
 * version they were placed under (OrderDetail), so later versions never change their rules.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $number
 * @property Carbon $effective_from Stored in UTC; chosen as the start of a day in Australia/Sydney
 * @property AllowanceMode $allowance_mode
 * @property int $published_by
 * @property Carbon $published_at
 * @property array{parts: array<string, list<array{type: string, key: string, data: array<string, mixed>}>>, windows: array<string, int>} $snapshot
 */
class ContractVersion extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract {
        BelongsToContract::save as private saveForContract;
    }

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'effective_from' => 'datetime',
            'published_at' => 'datetime',
            'allowance_mode' => AllowanceMode::class,
            'snapshot' => 'array',
        ];
    }

    /** @param  array<string, mixed>  $options */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('A published contract version can’t be changed. Publish a new version instead.');
        }

        return $this->saveForContract($options);
    }

    public function delete(): never
    {
        throw new LogicException('A published contract version can’t be deleted.');
    }

    /** @return BelongsTo<Staff, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'published_by');
    }

    /**
     * The one definition of "in force" (the highest-numbered version that has started), newest first. Every reader of the
     * live version uses it, so a rule about which versions count (for example a cancelled one) lands in one place.
     *
     * @param  Builder<ContractVersion>  $query
     * @return Builder<ContractVersion>
     */
    public function scopeLiveAt(Builder $query, ?DateTimeInterface $at = null): Builder
    {
        return $query->where('effective_from', '<=', $at ?? now())->orderByDesc('number');
    }

    /**
     * The instant this version starts. The column is written as a UTC wall-clock time and read back with the database
     * session's offset, which is not always UTC (a local Postgres is often set to Sydney or Melbourne), so the wall-clock
     * time is read as UTC again here. Show it in Australia/Sydney with ->setTimezone(TimeWindows::ZONE).
     */
    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->effective_from->format('Y-m-d H:i:s'), 'UTC');
    }

    /** Has its effective-from time passed? */
    public function hasStarted(?Carbon $at = null): bool
    {
        return $this->effective_from->lte($at ?? now());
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
