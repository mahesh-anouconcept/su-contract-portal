<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 21: integration credentials set by the super admin. Global (no contract). A secret lives
 * only in `secret`, encrypted by the model cast. Audit rows leave `secret` out and carry
 * `secret_set` and `secret_version` instead, so a change is visible without its value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('value', 255)->nullable();
            $table->text('secret')->nullable();
            $table->boolean('secret_set')->default(false);
            $table->unsignedInteger('secret_version')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_settings');
    }
};
