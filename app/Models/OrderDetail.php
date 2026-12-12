<?php

namespace App\Models;

use App\Enums\ApprovalMode;
use App\Enums\FieldShowsOn;
use App\Enums\OrderState;
use App\Exceptions\ContractMismatch;
use App\Lunar\Models\OrderLine;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Our record beside a Lunar order: the contract version it was placed under, and the values of
 * the contract's checkout fields. Written only by App\ContractEngine\ContractVersions::pinOrder().
 * The pinned version and order never change, and the record is never deleted (database too).
 * Task 12B adds the state (OrderState: written only by App\Orders\OrderStates), the buyer, the
 * wearer, the money totals in integer cents and the payment time.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $contract_version_id
 * @property string|null $checkout_key the idempotency key of the checkout that placed the order
 * @property string|null $payment_intent_id Stripe's intent for the card total, set when the card form is opened
 * @property list<array{key: string, label: string, type: string, value: string, shows_on: list<string>}> $checkout_fields
 * @property OrderState $state
 * @property int|null $order_batch_id the bulk order this order was placed in, if any (one comment thread for the batch)
 * @property int|null $buyer_membership_id the person who placed the order
 * @property int|null $wearer_membership_id the person the uniform is for
 * @property int $employer_total_cents what the employer pays, GST included
 * @property int $card_total_cents what the person pays by card, GST included
 * @property int $gst_total_cents the GST inside both totals
 * @property ApprovalMode|null $approval_mode the mode that applied when the order was placed
 * @property Carbon|null $submitted_at
 * @property Carbon|null $card_paid_at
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
            'state' => OrderState::class,
            'approval_mode' => ApprovalMode::class,
            'employer_total_cents' => 'integer',
            'card_total_cents' => 'integer',
            'gst_total_cents' => 'integer',
            'submitted_at' => 'datetime',
            'card_paid_at' => 'datetime',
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

    /** @return BelongsTo<Membership, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'buyer_membership_id');
    }

    /** @return BelongsTo<Membership, $this> */
    public function wearer(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'wearer_membership_id');
    }

    /** @return BelongsTo<OrderBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(OrderBatch::class, 'order_batch_id');
    }

    /** @return HasMany<OrderApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(OrderApproval::class, 'order_id', 'order_id');
    }

    /** @return HasMany<OrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class, 'order_id', 'order_id');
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
