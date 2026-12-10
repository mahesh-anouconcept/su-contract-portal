<?php

namespace App\Models;

use App\ContractEngine\PersonAddresses;
use App\Enums\AustralianState;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
use App\Restore\RestoreRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A person's own delivery address (task 12D). Personal data: shown only to the person, the
 * admins above them and Southern Uniforms staff. Nothing is mass-assigned: only
 * App\ContractEngine\PersonAddresses writes it, after its access checks.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $membership_id
 * @property string $label
 * @property string $recipient
 * @property string $line_one
 * @property string|null $line_two
 * @property string $suburb
 * @property AustralianState $state
 * @property string $postcode
 * @property string $country
 * @property string|null $phone
 * @property string|null $instructions
 * @property bool $is_default
 * @property string|null $gnaf_pid
 */
class PersonAddress extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable;
    use BelongsToContract;
    use RecycleBinRecord;

    /** The fields a person or admin fills in. */
    public const FIELDS = ['label', 'recipient', 'line_one', 'line_two', 'suburb', 'state', 'postcode', 'phone', 'instructions'];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'state' => AustralianState::class,
            'is_default' => 'boolean',
        ];
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** One line, for lists: "Home: 1 Smith Street, Parramatta NSW 2150". */
    public function summary(): string
    {
        $street = collect([$this->line_one, $this->line_two])->filter()->implode(', ');

        return "{$this->label}: {$street}, {$this->suburb} {$this->state->value} {$this->postcode}";
    }

    public static function recycleTypeLabel(): string
    {
        return 'Address';
    }

    public function recycleLabel(): string
    {
        return $this->summary();
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [$this->membership()->withTrashed()->first()];
    }

    /**
     * A person keeps at most PersonAddresses::MAX_PER_PERSON live addresses, so a restore may not go over it.
     * It locks the owner's membership row first, as PersonAddresses::save does, so a second address added
     * at the same moment cannot slip past the count.
     */
    public function checkRestore(?Membership $by): void
    {
        DB::transaction(function (): void {
            Membership::query()->withTrashed()->whereKey($this->membership_id)->lockForUpdate()->first();

            if (static::query()->where('membership_id', $this->membership_id)->count() >= PersonAddresses::MAX_PER_PERSON) {
                throw new RestoreRefused('This person already has '.PersonAddresses::MAX_PER_PERSON.' addresses. Delete one first.');
            }
        });
    }

    /** It never comes back as a second default: it returns as an ordinary address. */
    public function prepareRestore(): void
    {
        $this->forceFill(['is_default' => false]);
    }

    /** If the person has no default now (their only address was this one), the restored address becomes it. */
    public function afterRestore(): void
    {
        $hasDefault = static::query()->where('membership_id', $this->membership_id)->where('is_default', true)->exists();

        if (! $hasDefault) {
            $this->forceFill(['is_default' => true])->save();
        }
    }

    /**
     * Audit rows take the contract from the record itself, never from the request.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
