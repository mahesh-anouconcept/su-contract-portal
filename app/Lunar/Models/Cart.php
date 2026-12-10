<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use LogicException;
use Lunar\Base\Addressable;
use Lunar\Base\LunarUser;
use Lunar\Base\Purchasable;
use Lunar\DataTypes\ShippingOption;
use Lunar\Models\Cart as LunarCart;
use Lunar\Models\Contracts\TaxZone;
use Lunar\Models\Customer;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A contract member's cart. Only App\Lunar\ContractCart writes it. Lunar's user, customer, merge
 * and coupon links stay empty (also a database CHECK): the membership is the owner.
 *
 * @property int $contract_id
 * @property int $membership_id
 */
final class Cart extends LunarCart implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * Lines left out of the totals because the contract no longer sells or prices them, each with
     * its unavailableReason. Set by App\Lunar\Cart\ContractCart on every calculation.
     *
     * @var list<CartLine>
     */
    public array $unavailableLines = [];

    public function initializeOwnedCatalogueRecord(): void
    {
        // Lunar's activity log is not contract-scoped; the audit log records every change instead.
        $this->disableLogging();
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** Refuses a cart that has picked up a Lunar association this path never makes. */
    public function assertMemberOnly(): void
    {
        $this->assertInCurrentContract();

        if ($this->user_id !== null || $this->customer_id !== null || $this->merged_id !== null || filled($this->coupon_code)) {
            throw new ContractMismatch('This cart has an association the portal does not allow.');
        }
    }

    /*
     * Lunar's own cart actions skip the contract catalogue, write lines in bulk without audits,
     * attach users, customers and merges, or write addresses, shipping, tax zones and orders that
     * the checkout tasks have not built yet. Only App\Lunar\Cart\ContractCart changes a cart.
     */

    /** @param array<string, mixed> $meta */
    public function add(Purchasable $purchasable, int $quantity = 1, array $meta = [], bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    /** @param iterable<mixed> $lines */
    public function addLines(iterable $lines): never
    {
        self::refuseLunarAction();
    }

    public function remove(int $cartLineId, bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    /** @param array<string, mixed>|null $meta */
    public function updateLine(int $cartLineId, int $quantity, ?array $meta = null, bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    /** @param Collection<int, mixed> $lines */
    public function updateLines(Collection $lines): never
    {
        self::refuseLunarAction();
    }

    public function clear(): never
    {
        self::refuseLunarAction();
    }

    public function associate(LunarUser $user, string $policy = 'merge', bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    public function setCustomer(Customer $customer): never
    {
        self::refuseLunarAction();
    }

    /** @param array<string, mixed>|Addressable $address */
    public function addAddress(array|Addressable $address, string $type, bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    /** @param array<string, mixed>|Addressable $address */
    public function setShippingAddress(array|Addressable $address, bool $clearTaxZone = true): never
    {
        self::refuseLunarAction();
    }

    /** @param array<string, mixed>|Addressable $address */
    public function setBillingAddress(array|Addressable $address): never
    {
        self::refuseLunarAction();
    }

    public function setShippingOption(ShippingOption $option, bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    public function setTaxZone(?TaxZone $taxZone, bool $refresh = true): never
    {
        self::refuseLunarAction();
    }

    public function createOrder(bool $allowMultipleOrders = false, ?int $orderIdToUpdate = null): never
    {
        self::refuseLunarAction();
    }

    private static function refuseLunarAction(): never
    {
        throw new LogicException('Change contract carts through App\Lunar\Cart\ContractCart.');
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->exists && $this->isDirty('membership_id')) {
            throw new ContractMismatch;
        }

        $this->assertMemberOnly();

        if (! Membership::query()->whereKey($this->membership_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
