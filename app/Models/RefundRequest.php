<?php

namespace App\Models;

use App\Enums\RefundStatus;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Carbon\CarbonImmutable;
use Database\Factories\RefundRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A card refund for part of one order line. Written only by App\Orders\RefundRequests, in the
 * same transaction as the state change that caused it, so a crash can never lose one. Task 14's
 * RefundSender turns it into one Stripe refund, exactly once (the idempotency key is this row's
 * id), and RefundReconciler settles it from Stripe's events.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $order_line_id
 * @property string $cause what triggered it, for example "exit:rejected"
 * @property int $amount_cents
 * @property RefundStatus $status
 * @property string|null $payment_intent_id
 * @property string|null $stripe_refund_id
 * @property int $attempts
 * @property string|null $failure_reason
 * @property string|null $alternative_refund_reference
 * @property CarbonImmutable|null $alternative_refund_recorded_at
 * @property CarbonImmutable $created_at
 */
class RefundRequest extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @use HasFactory<RefundRequestFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => RefundStatus::class,
            'amount_cents' => 'integer',
            'attempts' => 'integer',
            'alternative_refund_recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
