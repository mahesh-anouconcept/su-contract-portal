<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Units that staff chose never to bill again when they voided an invoice. They count as handled, so
 * the billing job leaves them alone. Add-only. Written only by App\Invoicing\InvoiceVoids.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $invoice_id
 * @property int $order_id
 * @property int $order_line_id
 * @property int $units
 * @property int $cents
 * @property string $reason
 */
class InvoiceWriteOff extends Model implements AuditableContract, ContractOwned, MoneyRecord
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;
    use RefusesDeletion;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['units' => 'integer', 'cents' => 'integer'];
    }

    protected function guardWrite(): void
    {
        throw new LogicException('Write-offs are add-only.');
    }
}
