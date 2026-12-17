<?php

use App\Allowances\OrderLines;
use App\Enums\OrderState;
use App\Models\Membership;
use App\Models\OrderReturn;
use App\Orders\OrderActor;
use App\Orders\OrderStates;
use App\Orders\SavedOrderLines;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/*
 * Task 16B-1: returns.
 */

/**
 * A client world whose order has fully shipped and was delivered at $deliveredAt (UTC). Lines: 2 funded
 * units (the employer pays, from the allowance) and 3 units the person paid for by card, $11.00 each.
 * The east user is the buyer. Returns the world plus: orderId, funded, card (line ids).
 *
 * @param  array<string, mixed>|null  $world  an orderWorld(legacy: true), when the test needs its own allowance
 * @param  array<string, int>  $windows  contract windows, for example ['return_days' => 3]
 * @param  array<string, mixed>  $extraParts  contract parts added to the version the order is placed under
 * @return array<string, mixed>
 */
function returnWorld(?array $world = null, string $deliveredAt = '2027-03-01 02:00:00', bool $delivered = true, array $windows = [], array $extraParts = []): array
{
    $world ??= orderWorld(approvals: ['mode' => 'none'], allowance: 4);
    // The order is placed under this version, so its return terms are the ones below.
    publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'none']),
        'returns' => [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Changed my mind']]]],
        'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]],
        ...$extraParts,
    ], $windows, withDefaults: true); // $extraParts replace whole parts (decoration), so the required blocks beside them come from the defaults
    [$w, $id] = shippingOrder($world);
    app()->bind(OrderLines::class, SavedOrderLines::class); // the real lines (the way the app binds them), not the stub that placed the order
    [$funded, $card] = shippingLines($id);

    foreach ([$funded, $card] as $lineId) {
        DB::table('lunar_order_lines')->where('id', $lineId)->update(['shipped' => DB::raw('quantity')]);
    }

    forceState($id, 'shipped');

    if ($delivered) {
        test()->travelTo(Carbon::parse($deliveredAt, 'UTC'));
        app(OrderStates::class)->move($id, OrderState::Delivered, OrderActor::system('test'));
        test()->travelBack();
    }

    $w['contract']->refresh(); // publishing saved the contract again

    return [...$w, 'orderId' => $id, 'funded' => $funded, 'card' => $card];
}

/** Staff holding every return permission (and refund and cover permissions where a test needs them). */
function returnStaff(array $extra = []): Staff
{
    return signedIn(staffWith(['ViewAny:OrderReturn', 'Create:OrderReturn', 'Approve:OrderReturn', 'Receive:OrderReturn', ...$extra]));
}

/**
 * Asks for a return as the given person (a client person is signed in first). Units are line id => count.
 *
 * @param  array<int, int>  $units
 */
function askReturn(Membership|Staff $by, int $orderId, array $units, string $kind = 'change_of_mind', string $reason = 'Wrong size', ?string $note = null, ?string $token = null): OrderReturn
{
    $by instanceof Membership ? actAs($by) : signedIn($by);

    return app(ReturnRequests::class)->request($orderId, $by, $kind, $reason, $note, $units, $token ?? ReturnRequests::newToken());
}

/**
 * Takes a requested return through approval and receipt. $conditions is line id => [received, condition]; by default
 * every line arrives in full, as new.
 *
 * @param  array<int, array{received: int, condition: string|null}>|null  $conditions
 */
function receiveReturn(OrderReturn $return, ?Staff $staff = null, ?array $conditions = null): OrderReturn
{
    $staff ??= returnStaff();
    signedIn($staff);
    app(ReturnRequests::class)->approve($return->id, $staff);
    $items = $conditions ?? $return->lines->mapWithKeys(fn ($line): array => [$line->order_line_id => ['received' => $line->quantity, 'condition' => 'as_new']])->all();

    return app(ReturnRequests::class)->receive($return->id, $items, $staff);
}

/** Asks for, approves, receives and completes a return, all lines in full and as new unless told otherwise. */
function finishReturn(Membership|Staff $by, int $orderId, array $units, ?array $conditions = null, string $kind = 'change_of_mind'): OrderReturn
{
    $return = askReturn($by, $orderId, $units, $kind, $kind === 'faulty' ? 'Faulty item' : 'Wrong size');
    $staff = returnStaff();
    receiveReturn($return->fresh('lines'), $staff, $conditions);
    signedIn($staff);

    return app(ReturnCompletion::class)->complete($return->id, $staff);
}

/** A line's counts straight from the database. */
function lineCounts(int $lineId): array
{
    $row = DB::table('lunar_order_lines')->where('id', $lineId)->first();

    return ['shipped' => $row->shipped, 'returned' => $row->returned];
}

/** The refund amounts of an order by cause, straight from the database. */
function refundCauses(int $orderId): array
{
    return DB::table('refund_requests')->where('order_id', $orderId)->orderBy('id')->pluck('amount_cents', 'cause')->all();
}
