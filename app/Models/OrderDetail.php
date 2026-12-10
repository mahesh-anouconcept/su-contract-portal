<?php

namespace App\Models;

use App\Enums\FieldShowsOn;
use App\Exceptions\ContractMismatch;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Our record beside a Lunar order: the contract version it was placed under, and the values of
 * the contract's checkout fields. Written only by App\ContractEngine\ContractVersions::pinOrder().
 * The pinned version and order never change, and the record is never deleted (database too).
 * 12B adds the buyer, wearer and payer.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $contract_version_id
 * @property list<array{key: string, label: string, type: string, value: string, shows_on: list<string>}> $checkout_fields
 */
class OrderDetail extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract {
        BelongsToContract::guardWrite as private guardContractWrite;
    }

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'checkout_fields' => 'array',
        ];
    }

    /** @return BelongsTo<ContractVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ContractVersion::class, 'contract_version_id');
    }

    /**
     * The checkout field values to show in one place (order page, invoice, packing slip), as
     * plain text label and value pairs. Output must be escaped wherever it is shown.
     *
     * @return list<array{label: string, value: string}>
     */
    public function fieldsShownOn(FieldShowsOn $place): array
    {
        return array_values(array_map(
            fn (array $field): array => ['label' => $field['label'], 'value' => $field['value']],
            array_filter($this->checkout_fields, fn (array $field): bool => in_array($place->value, $field['shows_on'], true)),
        ));
    }

    public function delete(): never
    {
        throw new LogicException('Order details are never deleted.');
    }

    protected function guardWrite(): void
    {
        if ($this->exists && $this->isDirty(['contract_version_id', 'order_id'])) {
            throw new ContractMismatch('An order keeps the contract version it was placed under.');
        }

        $this->guardContractWrite();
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
