<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 8: the contract builder. Each contract holds one row per part (Basic info, Delivery, ...)
 * with the part's ordered blocks as jsonb. Contracts also gain the client's name and the indexes
 * the contracts list searches and filters by.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('part', 30);
            $table->jsonb('blocks')->default('[]');
            $table->timestamps();

            $table->unique(['contract_id', 'part']);
        });

        DB::statement("alter table contract_parts add constraint contract_parts_part check (part in ('basic_info', 'people_accounts', 'client_access', 'products_prices', 'ordering', 'payments', 'delivery', 'returns', 'invoices') and jsonb_typeof(blocks) = 'array' and jsonb_array_length(blocks) <= 20)");

        Schema::table('contracts', function (Blueprint $table) {
            $table->string('client_name', 120)->nullable()->after('name');
            $table->index('status');
        });

        DB::statement('create index contracts_name_lower_index on contracts (lower(name))');
    }

    public function down(): void
    {
        DB::statement('drop index if exists contracts_name_lower_index');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('client_name');
        });

        Schema::dropIfExists('contract_parts');
    }
};
