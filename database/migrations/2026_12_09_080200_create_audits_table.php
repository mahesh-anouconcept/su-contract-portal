<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $connection = config('audit.drivers.database.connection', config('database.default'));
        $table = config('audit.drivers.database.table', 'audits');

        Schema::connection($connection)->create($table, function (Blueprint $table) {

            $morphPrefix = config('audit.user.morph_prefix', 'user');

            $table->bigIncrements('id');
            $table->foreignId('contract_id')->nullable()->constrained()->restrictOnDelete();
            $table->string($morphPrefix.'_type')->nullable();
            $table->unsignedBigInteger($morphPrefix.'_id')->nullable();
            $table->string('event');
            $table->morphs('auditable');
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
            $table->char('hash', 64);

            $table->index([$morphPrefix.'_id', $morphPrefix.'_type']);
            $table->index('contract_id');
        });

        // One row holding the latest chain hash; locked by each append so the chain cannot fork.
        Schema::connection($connection)->create('audit_chain_head', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('hash', 64)->default(''); // varchar: char() would pad '' with spaces
        });
        DB::connection($connection)->table('audit_chain_head')->insert(['id' => 1, 'hash' => '']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_chain_head');

        $connection = config('audit.drivers.database.connection', config('database.default'));
        $table = config('audit.drivers.database.table', 'audits');

        Schema::connection($connection)->drop($table);
    }
};
