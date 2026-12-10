<?php

namespace App\Models;

use App\Enums\AustralianState;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
class PersonAddress extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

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
