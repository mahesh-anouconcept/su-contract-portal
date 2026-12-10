<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A payment received against a sent invoice, or the reversal of one (a correction is a new row,
 * never an edit). Add-only: the model and the database refuse any change or removal. Written only
 * by App\Invoicing\InvoicePayments.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $invoice_id
 * @property string $kind payment or reversal
 * @property int $amount_cents
 * @property int|null $reverses_payment_id
 * @property CarbonImmutable $paid_on
 * @property string|null $reference
 * @property string|null $note
 * @property int|null $recorded_by_staff_id
 * @property string $recorded_by_label
 */
class InvoicePayment extends Model implements AuditableContract, ContractOwned, MoneyRecord
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;
    use RefusesDeletion;

    public const PAYMENT = 'payment';

    public const REVERSAL = 'reversal';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'paid_on' => 'immutable_date'];
    }

    protected function guardWrite(): void
    {
        throw new LogicException('Payments are add-only. Reverse a payment with a new entry.');
    }
}
