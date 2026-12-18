<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BP1a: the global block library (staff-only, shared across contracts). A library block is
 * retired, never deleted. It has no part: a saved block fits any part. Audited by the model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('icon', 20);
            $table->timestampTz('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_blocks');
    }
};
