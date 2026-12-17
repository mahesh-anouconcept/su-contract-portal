<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Illuminate\Support\Carbon;
use LogicException;
use Lunar\Models\OrderLine as LunarOrderLine;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One line of an order: one payer, one allowance group (or none), one variant. Its unit price is
 * GST included and its total is always unit price times quantity (also a database CHECK). The
 * shipped, returned and employer-covered counts are written by the tasks that own those moves.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $membership_id
 * @property string $line_type product, decoration, freight or adjustment
 * @property int|null $product_id
 * @property int $contract_version_id
 * @property string $payer
 * @property int|null $allowance_group_id
 * @property int $unit_price
 * @property int $quantity
 * @property int $total
 * @property int $tax_total
 * @property int $shipped
 * @property int $cancelled units cancelled after part of the order shipped (shipped + cancelled never go above the quantity)
 * @property int $returned
 * @property int $stock_held units still held out of tracked stock (taken at checkout; given back on cancel or return; 0 when the warehouse holds the stock)
 * @property int $employer_units
 * @property bool $over_limit went past the limit and is paid by the company once the named approver approves it
 * @property Carbon|null $over_limit_approved_at
 */
final class OrderLine extends LunarOrderLine implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var array<string, string> */
    protected $casts = [
        'tax_breakdown' => 'array',
        'meta' => 'array',
        'unit_price' => 'integer',
        'unit_quantity' => 'integer',
        'quantity' => 'integer',
        'sub_total' => 'integer',
        'discount_total' => 'integer',
        'tax_total' => 'integer',
        'total' => 'integer',
        'shipped' => 'integer',
        'cancelled' => 'integer',
        'stock_held' => 'integer',
        'returned' => 'integer',
        'employer_units' => 'integer',
        'over_limit' => 'boolean',
        'over_limit_approved_at' => 'datetime',
    ];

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
        if ($this->exists && $this->isDirty(['order_id', 'membership_id', 'line_type', 'product_id', 'contract_version_id', 'payer', 'allowance_group_id', 'over_limit', 'unit_price', 'purchasable_id', 'purchasable_type'])) {
            throw new ContractMismatch('An order line keeps its item, price and payer.');
        }

        if (! Order::query()->whereKey($this->order_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
