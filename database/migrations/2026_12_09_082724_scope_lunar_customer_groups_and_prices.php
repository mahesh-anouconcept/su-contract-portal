<?php

use App\Enums\ContractStatus;
use App\Lunar\Models\CustomerGroup;
use App\Models\Contract;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('lunar_customer_groups')->exists() || DB::table('lunar_prices')->exists()) {
            throw new LogicException('Existing Lunar groups or prices require a reviewed contract assignment before migration.');
        }

        Schema::table('lunar_customer_groups', function (Blueprint $table) {
            $table->foreignId('contract_id')->unique()->constrained()->restrictOnDelete();
            $table->unique(['contract_id', 'id'], 'lunar_groups_contract_id_key');
        });

        Schema::table('lunar_prices', function (Blueprint $table) {
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('customer_group_id')->change();
            $table->unsignedBigInteger('currency_id')->change();
            $table->foreign(['contract_id', 'customer_group_id'], 'lunar_prices_contract_group_fk')
                ->references(['contract_id', 'id'])->on('lunar_customer_groups')->restrictOnDelete();
            $table->foreign(['contract_id', 'priceable_id'], 'lunar_prices_contract_variant_fk')
                ->references(['contract_id', 'product_variant_id'])->on('contract_product_variants')->restrictOnDelete();
            $table->unique(['customer_group_id', 'priceable_type', 'priceable_id', 'currency_id', 'min_quantity'], 'lunar_prices_group_variant_currency_quantity_key');
        });

        DB::statement("alter table lunar_prices add constraint lunar_prices_catalogue_check check (min_quantity = 1 and priceable_type = 'product_variant' and price >= 0 and compare_price >= 0)");
        DB::statement('alter table lunar_customer_groups add constraint lunar_groups_no_default_check check (not "default")');

        Contract::query()->where('status', '<>', ContractStatus::Archived)->eachById(CustomerGroup::provisionFor(...));
    }

    public function down(): void
    {
        DB::statement('alter table lunar_prices drop constraint lunar_prices_catalogue_check');
        DB::statement('alter table lunar_customer_groups drop constraint lunar_groups_no_default_check');

        Schema::table('lunar_prices', function (Blueprint $table) {
            $table->dropForeign('lunar_prices_contract_variant_fk');
            $table->dropForeign('lunar_prices_contract_group_fk');
            $table->dropUnique('lunar_prices_group_variant_currency_quantity_key');
            $table->dropConstrainedForeignId('contract_id');
            $table->unsignedBigInteger('customer_group_id')->nullable()->change();
            $table->unsignedBigInteger('currency_id')->nullable()->change();
        });

        Schema::table('lunar_customer_groups', function (Blueprint $table) {
            $table->dropUnique('lunar_groups_contract_id_key');
            $table->dropConstrainedForeignId('contract_id');
        });
    }
};
