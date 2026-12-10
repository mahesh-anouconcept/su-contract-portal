<?php

namespace App\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The units billed (or credited) for one order line on one invoice. The price includes GST;
 * gst_cents is this chunk's share, taken from the cumulative split (App\Invoicing\Apportion).
 * It changes only while the invoice is a draft (this model and the database both refuse it).
 *
 * @property int $id
 * @property int $contract_id
 * @property int $invoice_id
 * @property int $order_id
 * @property int $order_line_id
 * @property int|null $credits_line_id credit notes: the invoice line being credited
 * @property string $line_type
 * @property string $description
 * @property int $units
 * @property int $unit_price_cents
 * @property int $total_cents
 * @property int $gst_cents
 */
class InvoiceLine extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract {
        BelongsToContract::guardCreate as private guardContractCreate;
        BelongsToContract::guardWrite as private guardContractWrite;
    }

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['units' => 'integer', 'unit_price_cents' => 'integer', 'total_cents' => 'integer', 'gst_cents' => 'integer'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    protected function guardCreate(): void
    {
        $this->guardContractCreate();
        $this->assertInDraft();
    }

    protected function guardWrite(): void
    {
        $this->guardContractWrite();
        $this->assertInDraft();
    }

    private function assertInDraft(): void
    {
        if (Invoice::query()->whereKey($this->getOriginal('invoice_id') ?? $this->invoice_id)->value('status') !== Invoice::DRAFT) {
            throw new ContractMismatch('The lines of a sent invoice can’t change.');
        }
    }
}
