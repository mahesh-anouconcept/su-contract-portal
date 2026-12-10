<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The last number given in one series ("invoice" or "credit_note"). Global: one gap-free series
 * across every contract. Written only by App\Invoicing\InvoiceNumbers, under the row's lock.
 *
 * @property int $id
 * @property string $series
 * @property int $last_number
 */
class InvoiceCounter extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_number' => 'integer'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }
}
