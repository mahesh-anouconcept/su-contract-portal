<?php

namespace Tests\Support;

use App\Enums\Payer;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/**
 * Stand-in for task 13A's saved order lines: reads the same stub table the 12A stub fills.
 */
final class StubPlacedLines implements PlacedLines
{
    public function ofOrder(int $orderId): array
    {
        return DB::table('stub_order_lines')->where('order_id', $orderId)->where('contract_id', app(ContractContext::class)->id())
            ->orderBy('id')->get()
            ->map(fn (object $line): PlacedLine => new PlacedLine(
                (int) $line->id, (int) $line->membership_id, (int) $line->product_id, (string) $line->label, (int) $line->quantity, (int) $line->shipped,
                Payer::from($line->payer), $line->allowance_group_id === null ? null : (int) $line->allowance_group_id,
                (int) $line->unit_cents, (int) $line->line_total_cents, (int) $line->gst_cents,
            ))->all();
    }
}
