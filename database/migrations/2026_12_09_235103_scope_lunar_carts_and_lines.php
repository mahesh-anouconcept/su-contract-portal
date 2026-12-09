<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 6B: every cart and cart line belongs to one contract, and each cart to one member of it.
 * A line's cart must be in the line's contract (composite FK). Lunar's guest, user, customer,
 * merge and coupon links stay empty on this path, so the database refuses them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('lunar_carts')->exists() || DB::table('lunar_cart_lines')->exists()) {
            throw new LogicException('Existing Lunar carts require a reviewed contract assignment before migration.');
        }

        Schema::table('lunar_carts', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_id');
            $table->unique(['contract_id', 'id'], 'lunar_carts_contract_id_key');
            $table->foreign(['contract_id', 'membership_id'], 'lunar_carts_contract_membership_fk')
                ->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
        });

        Schema::table('lunar_cart_lines', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreign(['contract_id', 'cart_id'], 'lunar_cart_lines_contract_cart_fk')
                ->references(['contract_id', 'id'])->on('lunar_carts')->restrictOnDelete();
            $table->unique(['cart_id', 'purchasable_type', 'purchasable_id'], 'lunar_cart_lines_one_per_variant');
        });

        DB::statement('create unique index lunar_carts_one_open_per_member on lunar_carts (membership_id) where completed_at is null and deleted_at is null');
        DB::statement('alter table lunar_carts add constraint lunar_carts_member_only_check check (user_id is null and customer_id is null and merged_id is null and coupon_code is null)');
        DB::statement("alter table lunar_cart_lines add constraint lunar_cart_lines_variant_check check (purchasable_type = 'product_variant' and quantity >= 1)");
    }

    public function down(): void
    {
        DB::statement('alter table lunar_cart_lines drop constraint lunar_cart_lines_variant_check');
        DB::statement('alter table lunar_carts drop constraint lunar_carts_member_only_check');
        DB::statement('drop index lunar_carts_one_open_per_member');

        Schema::table('lunar_cart_lines', function (Blueprint $table) {
            $table->dropUnique('lunar_cart_lines_one_per_variant');
            $table->dropForeign('lunar_cart_lines_contract_cart_fk');
            $table->dropConstrainedForeignId('contract_id');
        });

        Schema::table('lunar_carts', function (Blueprint $table) {
            $table->dropForeign('lunar_carts_contract_membership_fk');
            $table->dropUnique('lunar_carts_contract_id_key');
            $table->dropColumn('membership_id');
            $table->dropConstrainedForeignId('contract_id');
        });
    }
};
