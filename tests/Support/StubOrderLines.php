<?php

namespace Tests\Support;

use App\Allowances\OrderLineFacts;
use App\Allowances\OrderLines;
use App\Orders\TaxBreakdowns;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A test double over the real order tables: it creates orders and lines with plain inserts (no
 * checkout needed), and its lockForLine() locks the lunar_orders row, so ledger tests need no
 * order_details row. coverUnits() records the call and the covered units instead of writing
 * refund requests, and can be told to fail. Tests of the real lines use App\Orders\SavedOrderLines.
 */
final class StubOrderLines implements OrderLines
{
    /** @var list<array{line: int, entries: list<int>}> covers recorded by coverUnits() */
    public static array $covered = [];

    public static bool $failCover = false;

    /** A new order in the contract, with no lines. */
    public static function order(int $contractId, ?ConnectionInterface $db = null): int
    {
        $db ??= DB::connection();
        $now = ['created_at' => now(), 'updated_at' => now()];
        $channel = $db->table('lunar_channels')->value('id')
            ?? $db->table('lunar_channels')->insertGetId(['name' => 'Webstore', 'handle' => 'webstore', 'default' => true, ...$now]);

        return $db->table('lunar_orders')->insertGetId([
            'contract_id' => $contractId, 'channel_id' => $channel, 'status' => 'placed', 'sub_total' => 0, 'tax_breakdown' => json_encode([]),
            'discount_total' => 0, 'shipping_total' => 0, 'tax_total' => 0, 'total' => 0, 'currency_code' => 'AUD', ...$now,
        ]);
    }

    /** Any version of the contract, or a bare one (with a staff publisher) if it has none. */
    public static function version(int $contractId, ?ConnectionInterface $db = null): int
    {
        $db ??= DB::connection();
        $found = $db->table('contract_versions')->where('contract_id', $contractId)->value('id');

        if ($found !== null) {
            return (int) $found;
        }

        $now = ['created_at' => now(), 'updated_at' => now()];
        $staff = $db->table('lunar_staff')->value('id')
            ?? $db->table('lunar_staff')->insertGetId(['first_name' => 'Stub', 'last_name' => 'Publisher', 'admin' => false, 'email' => 'stub-publisher@example.test', 'password' => 'x', ...$now]);

        return (int) $db->table('contract_versions')->insertGetId([
            'contract_id' => $contractId, 'number' => 1, 'effective_from' => now()->subYear(), 'allowance_mode' => 'next_reset',
            'published_by' => $staff, 'published_at' => now(), 'snapshot' => '{"parts":{},"windows":{}}', ...$now,
        ]);
    }

    /**
     * A line of $quantity units. Attributes: label, payer, employer_funded, paid_by_card,
     * allowance_group_id, unit_cents, gst_cents, shipped, returned, employer_units, delivered_on.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function line(int $contractId, int $membershipId, int $productId, int $quantity, array $attributes = [], ?int $orderId = null, ?ConnectionInterface $db = null): int
    {
        $db ??= DB::connection();
        $orderId ??= self::order($contractId, $db);
        $unit = (int) ($attributes['unit_cents'] ?? 0);
        $gst = (int) ($attributes['gst_cents'] ?? 0);
        $payer = $attributes['payer'] ?? (($attributes['paid_by_card'] ?? false) && ! ($attributes['employer_funded'] ?? true) ? 'employee' : 'employer');

        return $db->table('lunar_order_lines')->insertGetId([
            'contract_id' => $contractId, 'order_id' => $orderId, 'membership_id' => $membershipId, 'product_id' => $productId,
            'line_type' => 'product', 'contract_version_id' => self::version($contractId, $db),
            'type' => 'physical', 'description' => $attributes['label'] ?? 'Item', 'identifier' => 'SKU-'.$productId,
            'unit_price' => $unit, 'quantity' => $quantity, 'sub_total' => $unit * $quantity - $gst, 'discount_total' => 0, 'tax_total' => $gst, 'total' => $unit * $quantity,
            'tax_breakdown' => json_encode(TaxBreakdowns::gst([['total_cents' => $unit * $quantity, 'gst_cents' => $gst]])), 'payer' => $payer, 'allowance_group_id' => $attributes['allowance_group_id'] ?? null,
            'shipped' => $attributes['shipped'] ?? 0, 'returned' => $attributes['returned'] ?? 0, 'employer_units' => $attributes['employer_units'] ?? 0,
            'delivered_on' => $attributes['delivered_on'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function lockForLine(int $lineId): ?OrderLineFacts
    {
        $contract = app(ContractContext::class)->id();
        $line = DB::table('lunar_order_lines')->where('id', $lineId)->where('contract_id', $contract)->first();

        if ($line === null) {
            return null;
        }

        DB::table('lunar_orders')->where('id', $line->order_id)->where('contract_id', $contract)->lockForUpdate()->first();
        $line = DB::table('lunar_order_lines')->where('id', $lineId)->first();

        return new OrderLineFacts(
            (int) $line->id, (int) $line->order_id, (int) $line->membership_id, (int) $line->product_id,
            (int) $line->quantity, (int) $line->shipped, (int) $line->returned, $line->payer === 'employer', $line->payer === 'employee',
            $line->delivered_on === null ? null : CarbonImmutable::parse($line->delivered_on, 'Australia/Sydney'),
            (int) $line->unit_price,
        );
    }

    public function shipped(array $lineIds): array
    {
        return DB::table('lunar_order_lines')->whereIn('id', $lineIds)->where('contract_id', app(ContractContext::class)->id())
            ->pluck('shipped', 'id')->map(fn (mixed $shipped): int => (int) $shipped)->all();
    }

    public function coverUnits(OrderLineFacts $line, array $coverEntryIds): void
    {
        if (self::$failCover) {
            throw new RuntimeException('The refund request could not be written.');
        }

        DB::table('lunar_order_lines')->where('id', $line->id)->increment('employer_units', count($coverEntryIds));
        self::$covered[] = ['line' => $line->id, 'entries' => $coverEntryIds];
    }
}
