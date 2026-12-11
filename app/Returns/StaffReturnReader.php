<?php

namespace App\Returns;

use App\Auth\StaffContracts;
use App\Models\OrderReturn;
use App\Models\Scopes\ContractScope;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Admin\Models\Staff;

/**
 * The one place that reads returns across contracts, for staff (Task 16B-1). It lifts the contract
 * scope on the main query, then limits that query to the contracts the staff member may see
 * (StaffContracts), so a limited person never gets another contract's row. It is on the contract-scope
 * architecture test's allow-list. Related records are loaded by name, with the scope lifted, and are
 * reached only through a return that passed the limit. Nothing here writes. Actions on a return run
 * inside that return's own contract (ContractContext).
 */
final class StaffReturnReader
{
    /**
     * @return Builder<OrderReturn>
     */
    public function returns(?Staff $staff = null): Builder
    {
        $query = OrderReturn::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('order_returns.*')
            ->with(['contract', 'lines' => fn ($relation) => $relation->withoutGlobalScope(ContractScope::class)]);
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        return $ids === null ? $query : $query->whereIn('order_returns.contract_id', $ids);
    }

    /** One return the person may see, or null. Another contract's return is simply not found. */
    public function find(int $returnId, ?Staff $staff = null): ?OrderReturn
    {
        return $this->returns($staff)->where('order_returns.id', $returnId)->first();
    }
}
