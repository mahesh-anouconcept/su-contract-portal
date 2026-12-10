<?php

namespace App\Shipping;

use App\Auth\StaffContracts;
use App\Models\Contract;
use App\Models\Scopes\ContractScope;
use App\Models\Shipment;
use App\Models\ShipStationDispatch;
use App\Support\ContractContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Admin\Models\Staff;

/**
 * The only class in the shipping code that lifts the contract scope (it is on the contract-scope
 * architecture test's allow-list). ShipStation's reports carry no contract, so the contract is found
 * here, from our own dispatch record, and nowhere else.
 *
 * - within(): finds the dispatch by its order key AND the ShipStation order id AND our store id
 *   (never by the key alone, so a forged or foreign shipment finds nothing), then runs the callback
 *   inside that dispatch's contract. The context is put back (cleared) afterwards, even on failure.
 * - dispatches() and shipmentsNeedingAttention(): what the staff dispatch page shows, limited to the
 *   contracts the signed-in staff member may see (as StaffOrderReader does).
 *
 * Nothing here writes.
 */
final class ShipStationOrderLookup
{
    public function __construct(private readonly ContractContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(ShipStationDispatch): T  $callback
     * @return T|null null when no dispatch of ours matches
     */
    public function within(string $orderKey, int $shipStationOrderId, string $storeId, Closure $callback): mixed
    {
        $dispatch = ShipStationDispatch::query()->withoutGlobalScope(ContractScope::class)
            ->where('order_key', $orderKey)
            ->where('shipstation_order_id', $shipStationOrderId)
            ->where('store_id', $storeId)
            ->where('status', ShipStationDispatch::SENT)
            ->first();

        $contract = $dispatch === null ? null : Contract::query()->find($dispatch->contract_id);

        if ($dispatch === null || $contract === null) {
            return null;
        }

        // run() puts back what was there before in a finally block; a poll or webhook had none, so it is cleared.
        return $this->context->run($contract, fn () => $callback($dispatch));
    }

    /**
     * Dispatch rows in the contracts the person may see, newest first.
     *
     * @return Builder<ShipStationDispatch>
     */
    public function dispatches(?Staff $staff = null): Builder
    {
        $query = ShipStationDispatch::query()->withoutGlobalScope(ContractScope::class)->with('contract');
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        return $ids === null ? $query : $query->whereIn('contract_id', $ids);
    }

    public function dispatch(int $dispatchId, ?Staff $staff = null): ?ShipStationDispatch
    {
        return $this->dispatches($staff)->whereKey($dispatchId)->first();
    }

    /**
     * Shipments staff must look at: skipped ones, and ones voided after they were processed.
     *
     * @return Builder<Shipment>
     */
    public function shipmentsNeedingAttention(?Staff $staff = null): Builder
    {
        $query = Shipment::query()->withoutGlobalScope(ContractScope::class)->with('contract')
            ->where(fn (Builder $needs) => $needs->where('status', Shipment::SKIPPED)->orWhereNotNull('voided_at'));
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        return $ids === null ? $query : $query->whereIn('contract_id', $ids);
    }
}
