<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use LogicException;
use Lunar\Models\OrderAddress as LunarOrderAddress;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The copy of an address kept on an order (shipping or billing). Later edits to the address it was
 * copied from never change it, and nothing changes it after the order is placed.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property string $type
 */
final class OrderAddress extends LunarOrderAddress implements AuditableContract, ContractOwned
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

    /** Orders are history: they are never deleted (the database refuses it through the keys). */
    public function delete(): never
    {
        throw new LogicException('Orders are never deleted.');
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->exists) {
            throw new ContractMismatch('An order’s address is never changed after it is placed.');
        }

        if (! Order::query()->whereKey($this->order_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
