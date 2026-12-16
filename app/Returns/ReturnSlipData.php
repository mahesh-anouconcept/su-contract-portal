<?php

namespace App\Returns;

use App\ContractEngine\ClientIdentity;
use App\Lunar\Models\OrderLine;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Support\ContractContext;

/** The plain values of a returns slip (a printable HTML page, no PDF). Read inside the return's contract; every value is shown escaped. */
final class ReturnSlipData
{
    public function __construct(private readonly ContractContext $context) {}

    /**
     * @return array{rma: string, order_id: int, contract: string, kind: string, status: string, reason: string, note: string|null, requested_on: string, lines: list<array{label: string, quantity: int}>, how_to_send: string}
     */
    public function for(OrderReturn $return): array
    {
        $order = OrderDetail::query()->where('order_id', $return->order_id)->firstOrFail();
        $labels = OrderLine::query()->whereIn('id', $return->lines->pluck('order_line_id'))->pluck('description', 'id');

        return [
            'rma' => $return->rma,
            'order_id' => $order->order_id,
            'contract' => app(ClientIdentity::class)->legalName($this->context->contract()),
            'kind' => $return->kindLabel(),
            'status' => $return->statusLabel(),
            'reason' => $return->reason,
            'note' => $return->note,
            'requested_on' => $return->created_at->timezone('Australia/Sydney')->format('j M Y'),
            'lines' => $return->lines->map(fn (OrderReturnLine $line): array => ['label' => (string) ($labels[$line->order_line_id] ?? 'Item'), 'quantity' => $line->quantity])->all(),
            'how_to_send' => 'Pack the items in their original packaging with this slip. Southern Uniforms will tell you where to send them. Who pays the return postage is agreed with Southern Uniforms, not in this portal.',
        ];
    }
}
