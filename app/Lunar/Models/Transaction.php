<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use LogicException;
use Lunar\Models\Transaction as LunarTransaction;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A payment record on an order (Stripe capture). Written once by the payment code and never
 * changed: a refund is a new row, never an edit.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 */
final class Transaction extends LunarTransaction implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var list<string> */
    protected $guarded = ['*'];

    public function initializeOwnedCatalogueRecord(): void
    {
        $this->disableLogging();
    }

    /** Payment history is never deleted. */
    public function delete(): never
    {
        throw new LogicException('Payments are never deleted.');
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->exists) {
            throw new ContractMismatch('A payment record is never changed.');
        }

        if (! Order::query()->whereKey($this->order_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
