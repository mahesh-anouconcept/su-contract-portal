<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G1, stock and checkout integrity. Three database guarantees:
 * - A variant has an `unavailable_at` stamp when staff withdraw it: the shop and checkout refuse it.
 * - A variant's stock count is never below 0 (the check backs up the locked re-check in checkout).
 * - An order line remembers how many of its units are still held out of tracked stock
 *   (`stock_held`, 0 for a variant the warehouse holds), so a cancel or a return gives back only
 *   what checkout took, once. It is never above the units ordered.
 * Whether the portal tracks a variant's stock is Lunar's own `purchasable` column:
 * 'always' (the warehouse holds the stock, the default) or 'in_stock' (the portal tracks it).
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('lunar.database.table_prefix', 'lunar_');

        Schema::table($prefix.'product_variants', function (Blueprint $table) {
            $table->timestamp('unavailable_at')->nullable();
        });

        Schema::table($prefix.'order_lines', function (Blueprint $table) {
            $table->integer('stock_held')->default(0);
        });

        // A count below 0 is reset to 0, and each reset leaves a movement row so history stays complete.
        foreach (DB::table($prefix.'product_variants')->where('stock', '<', 0)->orderBy('id')->get(['id', 'stock']) as $row) {
            DB::table('stock_movements')->insert([
                'product_variant_id' => $row->id, 'previous_quantity' => $row->stock, 'new_quantity' => 0,
                'reason' => 'Negative stock reset when stock checks were added', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table($prefix.'product_variants')->where('id', $row->id)->update(['stock' => 0]);
        }

        DB::unprepared(<<<SQL
            alter table {$prefix}product_variants add constraint {$prefix}product_variants_stock_check check (stock >= 0);
            alter table {$prefix}order_lines add constraint {$prefix}order_lines_stock_held_check check (stock_held >= 0 and stock_held <= quantity);
            SQL);
    }

    public function down(): void
    {
        $prefix = config('lunar.database.table_prefix', 'lunar_');

        DB::unprepared(<<<SQL
            alter table {$prefix}order_lines drop constraint {$prefix}order_lines_stock_held_check;
            alter table {$prefix}product_variants drop constraint {$prefix}product_variants_stock_check;
            SQL);

        Schema::table($prefix.'order_lines', fn (Blueprint $table) => $table->dropColumn('stock_held'));
        Schema::table($prefix.'product_variants', fn (Blueprint $table) => $table->dropColumn('unavailable_at'));
    }
};
