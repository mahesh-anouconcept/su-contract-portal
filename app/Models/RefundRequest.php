<?php

namespace App\Models;

use App\Enums\RefundStatus;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Carbon\CarbonImmutable;
use Database\Factories\RefundRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A request to refund part of one order line to the card. The refund sender turns it into one
 * Stripe refund, exactly once. Created by RefundRequests, advanced by RefundSender and
 * RefundReconciler: never by hand.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $order_line_id
 * @property string $cause
 * @property int $amount_cents
 * @property RefundStatus $status
 * @property string $payment_intent_id
 * @property string|null $stripe_refund_id
 * @property int $attempts
 * @property string|null $failure_reason
 * @property string|null $alternative_refund_reference
 * @property CarbonImmutable|null $alternative_refund_recorded_at
 * @property CarbonImmutable $created_at
 */
class RefundRequest extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<RefundRequestFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    /** @var list<string> */
    protected $fillable = ['order_id', 'order_line_id', 'cause', 'amount_cents', 'payment_intent_id'];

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
