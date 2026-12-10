<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 13B: the tables Filament's built-in CSV export needs (the export record and the database
 * notification that carries the download link), and the "recipient" flag on a membership: a
 * person someone orders for who never signs in (sub-agent contracts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table) {
            $table->id();
            $table->timestamp('completed_at')->nullable();
            $table->string('file_disk');
            $table->string('file_name')->nullable();
            $table->string('exporter');
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('successful_rows')->default(0);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->jsonb('data'); // jsonb: Filament's notification bell queries inside it on PostgreSQL
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::table('contract_user', function (Blueprint $table) {
            $table->boolean('is_recipient')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('contract_user', fn (Blueprint $table) => $table->dropColumn('is_recipient'));
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('exports');
    }
};
