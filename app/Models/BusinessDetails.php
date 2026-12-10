<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Southern Uniforms' own legal details, printed on every tax invoice. One row, global (not owned by
 * a contract). Written only by App\Invoicing\BusinessDetailsStore. Each sent invoice keeps its own
 * copy, so a later change never alters an invoice already sent.
 *
 * @property int $id
 * @property string $legal_name
 * @property string $abn
 * @property string $address
 * @property string $email
 * @property string|null $phone
 * @property string|null $payment_details
 */
class BusinessDetails extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    protected $table = 'business_details';

    /** @var list<string> */
    protected $fillable = [];

    /**
     * Global setting: audit rows carry no contract.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }

    /** @return array{legal_name: string, abn: string, address: string, email: string, phone: string|null, payment_details: string|null} */
    public function snapshot(): array
    {
        return [
            'legal_name' => $this->legal_name,
            'abn' => $this->abn,
            'address' => $this->address,
            'email' => $this->email,
            'phone' => $this->phone,
            'payment_details' => $this->payment_details,
        ];
    }
}
