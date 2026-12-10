<?php

use App\Enums\RefundStatus;
use App\Models\Contract;
use App\Models\RefundRequest;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/**
 * Two client worlds for the Task 11B reports, each with orders that are going ahead. Contract B is
 * built first, then A. The contract context is cleared at the end, as on a staff request.
 *
 *   A: East user $22.00 employer (2 tops), then $11.00 by card (allowance used up), West user $11.00
 *      employer. Employer $33.00, card $11.00, 3 orders.
 *   B: East user $11.00 employer, 1 order.
 *
 * @return array{a: array<string, mixed>, b: array<string, mixed>}
 */
function reportWorlds(): array
{
    $b = shopWorld();
    $b['order'] = placeShopOrder($b['eastUser'], $b['eastUser'], $b['tops'], 1);

    $a = shopWorld();
    $a['funded'] = placeShopOrder($a['eastUser'], $a['eastUser'], $a['tops'], 2);
    $a['mixed'] = placeShopOrder($a['eastUser'], $a['eastUser'], $a['tops'], 1);
    forceState($a['mixed']->order_id, 'approved');
    giveAddress($a['west']);
    $a['west'] = placeShopOrder($a['westUser'], $a['westUser'], $a['tops'], 1);
    app(ContractContext::class)->clear();

    return ['a' => $a, 'b' => $b];
}

/**
 * A refund request on one order's first line, in the order's contract.
 *
 * @param  array<string, mixed>  $attributes
 */
function refundOn(Contract $contract, int $orderId, int $cents, RefundStatus $status, array $attributes = []): RefundRequest
{
    return inContract($contract, function () use ($orderId, $cents, $status, $attributes): RefundRequest {
        $line = (int) DB::table('lunar_order_lines')->where('order_id', $orderId)->orderBy('id')->value('id');
        $refund = RefundRequest::factory()->create([
            'order_id' => $orderId, 'order_line_id' => $line, 'amount_cents' => $cents,
            'cause' => 'test:'.fake()->unique()->numerify('######'),
        ]);
        $sent = in_array($status, [RefundStatus::Sent, RefundStatus::Done], true) ? ['stripe_refund_id' => 're_test_'.$refund->id] : [];
        DB::table('refund_requests')->where('id', $refund->id)->update(['status' => $status->value, ...$sent, ...$attributes]);

        return $refund->refresh();
    });
}

/** The audit rows of one event name, newest first. */
function auditEvents(string $event): array
{
    return DB::table('audits')->where('event', $event)->orderByDesc('id')->get()->all();
}
