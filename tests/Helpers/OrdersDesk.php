<?php

use App\Enums\Payer;
use App\Models\Contract;
use App\Models\StaffContractAccess;
use App\Orders\OrderPayments;
use App\Support\ContractContext;
use Lunar\Admin\Models\Staff;

/**
 * Staff who are limited to the given contracts (Task 11A) and hold the given permissions.
 *
 * @param  list<string>  $permissions
 * @param  list<Contract>  $contracts
 */
function limitedStaff(array $permissions, array $contracts = [], array $attributes = []): Staff
{
    $staff = staffWith($permissions, ['contracts_limited' => true, ...$attributes]);

    foreach ($contracts as $contract) {
        (new StaffContractAccess)->forceFill(['staff_id' => $staff->id, 'contract_id' => $contract->id])->save();
    }

    return $staff;
}

/**
 * Two client worlds, each with one paid order that waits for Southern Uniforms approval (employer
 * pays two items, the person pays one by card). Contract B is built first, then A, as the order
 * tests do. The contract context is cleared at the end, as on a staff request.
 *
 * @return array{a: array<string, mixed>, b: array<string, mixed>, orderA: int, orderB: int}
 */
function deskWorlds(): array
{
    $b = orderWorld(approvals: ['mode' => 'su']);
    $orderB = submitOrder($b['eastUser'], $b['eastUser'], [
        plannedLine($b['product'], 2, group: $b['tops']->id),
        plannedLine($b['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($orderB);

    $a = orderWorld(approvals: ['mode' => 'su']);
    $orderA = submitOrder($a['eastUser'], $a['eastUser'], [
        plannedLine($a['product'], 2, group: $a['tops']->id),
        plannedLine($a['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($orderA);
    app(ContractContext::class)->clear();

    return ['a' => $a, 'b' => $b, 'orderA' => $orderA, 'orderB' => $orderB];
}
