<?php

use App\Allowances\Allowances;
use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractVersions;
use App\Enums\Payer;
use App\Lunar\Models\Order;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSubmission;
use App\Orders\PlannedLine;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lunar\Models\Currency;
use Tests\Support\StubOrderLines;

/** An empty Lunar order in the current contract, to attach order details to. */
function lunarOrder(): Order
{
    return Order::query()->findOrFail(StubOrderLines::order(app(ContractContext::class)->id()));
}

/**
 * A contract's parts with the "who pays" and approval blocks, in the builder's keys. Give them to
 * publishContractVersion(), which saves and publishes them through the builder's own services.
 *
 * @param  array<string, mixed>  $whoPays  `payer_model` (allowance, employer, person) and `card_extras_allowed`
 * @param  array<string, mixed>  $approvals  `mode`, `over_allocation_approver`, `expiry_days`
 * @param  string  $whoOrders  the who_can_order block's `who_orders`: people, others or both
 * @return array<string, mixed>
 */
function orderRuleParts(array $whoPays = ['payer_model' => 'allowance', 'card_extras_allowed' => true], array $approvals = ['mode' => 'su'], string $whoOrders = 'both'): array
{
    $approval = ['expiry_days' => 14, ...$approvals];

    if ($approval['mode'] === 'over_allocation_only') {
        $approval += ['over_allocation_approver' => 'su'];
    }

    return [
        ...contractParts(),
        'payments' => [['type' => 'who_pays', 'data' => $whoPays]],
        'ordering' => [
            ['type' => 'who_can_order', 'data' => ['who_orders' => $whoOrders, 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => $approval],
        ],
    ];
}

/**
 * A client world with a live version, a "Tops" allowance of $allowance units and a product in it.
 * The east user has started their allowance. Returns clientWorld() plus: product, tops, version.
 *
 * @param  array<string, mixed>  $whoPays
 * @param  array<string, mixed>  $approvals
 * @return array<string, mixed>
 */
function orderWorld(array $whoPays = ['payer_model' => 'allowance', 'card_extras_allowed' => true], array $approvals = ['mode' => 'su'], int $allowance = 2, string $whoOrders = 'both', bool $legacy = false): array
{
    useStubOrders();
    Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]));
    $w = clientWorld();
    $w['version'] = publishContractVersion(orderRuleParts($whoPays, $approvals, $whoOrders), legacy: $legacy);
    $w['contract']->refresh(); // publishing saved the contract again
    $w['product'] = contractProduct();
    $w['tops'] = allowanceGroup('Tops', [$w['product']], [['kind' => 'replacement', 'quantity' => $allowance]]);

    foreach (['eastUser', 'westUser', 'eastAdmin', 'owner'] as $who) {
        app(Allowances::class)->start($w[$who]);
    }

    return $w;
}

/**
 * Saves an order the way 13A will: a Lunar order, its contract terms (as $buyer) and the planned
 * lines in the stub tables. Returns the order id. $buyer is left signed in.
 *
 * @param  list<PlannedLine>  $plan
 */
function placeOrder(Membership $buyer, Membership $wearer, array $plan): int
{
    actAs($buyer);
    $order = lunarOrder();
    app(ContractVersions::class)->pinOrder($order->id, []);

    foreach ($plan as $line) {
        StubOrderLines::line(app(ContractContext::class)->id(), $wearer->id, $line->productId, $line->quantity, [
            'label' => $line->label,
            'employer_funded' => $line->payer === Payer::Employer && $line->allowanceGroupId !== null,
            'paid_by_card' => $line->payer === Payer::Employee,
            'payer' => $line->payer->value,
            'allowance_group_id' => $line->allowanceGroupId,
            'unit_cents' => $line->unitCents,
            'gst_cents' => $line->gstCents(),
        ], $order->id);
    }

    return $order->id;
}

/** One planned line, by default the employer paying for 1 funded top at $11.00 with $1.00 GST. */
function plannedLine(int $productId, int $quantity = 1, Payer $payer = Payer::Employer, ?int $group = null, int $unit = 1100, int $gst = 100): PlannedLine
{
    return new PlannedLine($productId, 'Polo shirt', $quantity, $payer, $group, $unit, $gst);
}

/** Places and submits an order for $wearer, bought by $buyer, with the given lines. Returns the order id. */
function submitOrder(Membership $buyer, Membership $wearer, array $plan): int
{
    $id = placeOrder($buyer, $wearer, $plan);
    actAs($buyer);
    app(OrderSubmission::class)->submit($id, $wearer);

    return $id;
}

function orderOf(int $orderId): OrderDetail
{
    return OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
}

/** An order's state, read straight from the database. */
function stateOf(int $orderId): string
{
    return (string) DB::table('order_details')->where('order_id', $orderId)->value('state');
}

/** Every order, approval, refund, log and allowance row plus the audit count, to prove a refused action changed nothing. */
function orderData(): string
{
    return json_encode([
        DB::table('order_details')->orderBy('id')->get(),
        DB::table('order_approvals')->orderBy('id')->get(),
        DB::table('refund_requests')->orderBy('id')->get(),
        DB::table('order_state_changes')->orderBy('id')->get(),
        allowanceData(),
    ]);
}

/** A client admin of the given branch who may approve orders (level 50). */
function approverIn(Account $account, int $level = 50): Membership
{
    $role = ClientRole::factory()->create(['name' => 'Approver '.Str::random(5), 'level' => $level, 'permissions' => [P::ORDER_OWN, P::APPROVE_ORDERS, P::VIEW_PEOPLE]]);

    return clientMember($account, $role);
}

/** Sets an order's state directly for test set-up, stepping round the database's state-move trigger. */
function forceState(int $orderId, string $state): void
{
    DB::statement('alter table order_details disable trigger order_details_state_moves');
    DB::table('order_details')->where('order_id', $orderId)->update(['state' => $state]);
    DB::statement('alter table order_details enable trigger order_details_state_moves');
}

function pinOrderIn(Contract $contract): int
{
    return inContract($contract, function () use ($contract): int {
        actAs(Membership::query()->where('contract_id', $contract->id)->orderBy('id')->firstOrFail()); // the main admin, who can order
        $order = lunarOrder();
        app(ContractVersions::class)->pinOrder($order->id, []);

        return $order->id;
    });
}
