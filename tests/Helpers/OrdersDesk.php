<?php

use App\Enums\OrderState;
use App\Enums\Payer;
use App\Models\Contract;
use App\Models\StaffContractAccess;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderPayments;
use App\Orders\OrderStates;
use App\Support\ContractContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    $b = orderWorld(approvals: ['mode' => 'su'], legacy: true);
    $orderB = submitOrder($b['eastUser'], $b['eastUser'], [
        plannedLine($b['product'], 2, group: $b['tops']->id),
        plannedLine($b['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($orderB);

    $a = orderWorld(approvals: ['mode' => 'su'], legacy: true);
    $orderA = submitOrder($a['eastUser'], $a['eastUser'], [
        plannedLine($a['product'], 2, group: $a['tops']->id),
        plannedLine($a['product'], 1, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($orderA);
    app(ContractContext::class)->clear();

    return ['a' => $a, 'b' => $b, 'orderA' => $orderA, 'orderB' => $orderB];
}

/**
 * Publishes a new live version of the current contract with this billing cycle (null: no invoice
 * block at all, as in a version published before the cycle existed), then places and submits an
 * order under it for the east user. The order pins that version. Returns the order id.
 *
 * @param  array<string, mixed>  $world  an orderWorld(legacy: true), in the current contract
 */
function orderUnderCycle(array $world, ?int $cycle, bool $paidByCard = true): int
{
    $parts = orderRuleParts(approvals: ['mode' => 'su']);

    if ($cycle === null) {
        // The builder always writes an invoice block, so only a version frozen below it has none.
        publishSnapshotDirect($parts);
    } else {
        $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $cycle, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]];
        publishContractVersion($parts, legacy: true); // an older stored version: the company pays up to a limit, and every order needs approval
    }

    $plan = [plannedLine($world['product'], 1, group: $world['tops']->id)];

    if ($paidByCard) {
        $plan[] = plannedLine($world['product'], 1, Payer::Employee);
    }

    $id = submitOrder($world['eastUser'], $world['eastUser'], $plan);

    if ($paidByCard) {
        app(OrderPayments::class)->received($id);
    }

    return $id;
}

/**
 * Approves an order as staff and moves it through the shipping states to delivered, as the system
 * does. The clock is at $deliveredAt for the last move, so that is the delivery time the portal records.
 */
function deliverOrder(int $orderId, Contract $contract, string $deliveredAt = '2027-03-01 02:00:00'): void
{
    inContract($contract, function () use ($orderId, $deliveredAt): void {
        $approver = staffWith(['Approve:Order']);
        asStaff($approver, fn () => app(OrderApprovals::class)->approve($orderId, $approver));
        $states = app(OrderStates::class);
        $system = OrderActor::system('test');
        $states->move($orderId, OrderState::SentToShipstation, $system);
        $states->move($orderId, OrderState::Shipped, $system);
        test()->travelTo(Carbon::parse($deliveredAt, 'UTC'));
        $states->move($orderId, OrderState::Delivered, $system);
        test()->travelBack();
    });
}

/**
 * Makes order $orderId a part-shipped order whose card line holds 3 units at $11.00 ($33.00), of which
 * $shipped have shipped. Returns the card line's id.
 */
function shipCardLine(int $orderId, int $shipped = 2): int
{
    forceState($orderId, 'partially_shipped');
    DB::table('lunar_order_lines')->where('order_id', $orderId)->where('payer', 'employee')->update([
        'quantity' => 3, 'shipped' => $shipped, 'unit_price' => 1100, 'total' => 3300, 'sub_total' => 3000, 'tax_total' => 300,
    ]);

    return (int) DB::table('lunar_order_lines')->where('order_id', $orderId)->where('payer', 'employee')->value('id');
}
