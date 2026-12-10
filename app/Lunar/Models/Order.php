<?php

namespace App\Lunar\Models;

use App\Models\Contracts\ContractOwned;
use LogicException;
use Lunar\Models\Order as LunarOrder;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A Lunar order in one contract. Only App\Orders\OrderPlacement writes it (at checkout). Money is
 * integer cents, GST included; the order's money and state that the portal acts on live in
 * order_details (App\Models\OrderDetail), which is the row every order action locks.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $sub_total
 * @property int $tax_total
 * @property int $total
 */
final class Order extends LunarOrder implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var array<string, string> */
    protected $casts = [
        'tax_breakdown' => 'array',
        'meta' => 'array',
        'placed_at' => 'datetime',
        'sub_total' => 'integer',
        'discount_total' => 'integer',
        'shipping_total' => 'integer',
        'tax_total' => 'integer',
        'total' => 'integer',
        'new_customer' => 'boolean',
    ];

    /** @var list<string> */
    protected $guarded = ['*'];

    public function initializeOwnedCatalogueRecord(): void
    {
        // Lunar's activity log is not contract-scoped; the audit log records every change instead.
        $this->disableLogging();
    }

    /** Orders are history: they are never deleted. */
    public function delete(): never
    {
        throw new LogicException('Orders are never deleted.');
    }
}
