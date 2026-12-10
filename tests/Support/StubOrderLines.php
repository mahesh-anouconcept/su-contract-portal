<?php

namespace Tests\Support;

use App\Allowances\OrderLineFacts;
use App\Allowances\OrderLines;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Stand-in order lines until task 13A builds them (plan: "the tests use a stub line table").
 * Orders and lines live in two stub tables; lockForLine() locks the order row like 13A will.
 */
final class StubOrderLines implements OrderLines
{
    /** @var list<array{line: int, entries: list<int>}> refund requests written by coverUnits() */
    public static array $covered = [];

    public static bool $failCover = false;

    public static function createTables(?string $connection = null): void
    {
        $schema = Schema::connection($connection);
        $schema->create('stub_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id');
        });
        $schema->create('stub_order_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('shipped')->default(0);
            $table->unsignedInteger('returned')->default(0);
            $table->unsignedInteger('employer_units')->default(0);
            $table->boolean('employer_funded')->default(true);
            $table->boolean('paid_by_card')->default(false);
            $table->date('delivered_on')->nullable();
            // Task 12B reads the same stub lines (Tests\Support\StubPlacedLines).
            $table->string('label')->default('Item');
            $table->string('payer')->default('employer');
            $table->unsignedBigInteger('allowance_group_id')->nullable();
            $table->unsignedBigInteger('unit_cents')->default(0);
            $table->unsignedBigInteger('line_total_cents')->default(0);
            $table->unsignedBigInteger('gst_cents')->default(0);
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public static function line(int $contractId, int $membershipId, int $productId, int $quantity, array $attributes = [], ?int $orderId = null): int
    {
        $orderId ??= DB::table('stub_orders')->insertGetId(['contract_id' => $contractId]);

        return DB::table('stub_order_lines')->insertGetId([
            'contract_id' => $contractId, 'order_id' => $orderId, 'membership_id' => $membershipId,
            'product_id' => $productId, 'quantity' => $quantity, ...$attributes,
        ]);
    }

    public function lockForLine(int $lineId): ?OrderLineFacts
    {
        $contract = app(ContractContext::class)->id();
        $line = DB::table('stub_order_lines')->where('id', $lineId)->where('contract_id', $contract)->first();

        if ($line === null) {
            return null;
        }

        DB::table('stub_orders')->where('id', $line->order_id)->where('contract_id', $contract)->lockForUpdate()->first();
        $line = DB::table('stub_order_lines')->where('id', $lineId)->first();

        return new OrderLineFacts(
            (int) $line->id, (int) $line->order_id, (int) $line->membership_id, (int) $line->product_id,
            (int) $line->quantity, (int) $line->shipped, (int) $line->returned, (bool) $line->employer_funded, (bool) $line->paid_by_card,
            $line->delivered_on === null ? null : CarbonImmutable::parse($line->delivered_on, 'Australia/Sydney'),
        );
    }

    public function shipped(array $lineIds): array
    {
        return DB::table('stub_order_lines')->whereIn('id', $lineIds)->where('contract_id', app(ContractContext::class)->id())
            ->pluck('shipped', 'id')->map(fn (mixed $shipped): int => (int) $shipped)->all();
    }

    public function coverUnits(OrderLineFacts $line, array $coverEntryIds): void
    {
        if (self::$failCover) {
            throw new RuntimeException('The refund request could not be written.');
        }

        DB::table('stub_order_lines')->where('id', $line->id)->increment('employer_units', count($coverEntryIds));
        self::$covered[] = ['line' => $line->id, 'entries' => $coverEntryIds];
    }
}
