<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Staff are pending until they accept their invitation; only activated staff can sign in.
        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->timestamp('activated_at')->nullable();
        });

        // Filament app MFA for client users (staff already have these columns from Lunar).
        Schema::table('users', function (Blueprint $table) {
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });

        // The staff password broker's own reset tokens, separate from client users'.
        Schema::create('staff_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_password_reset_tokens');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['app_authentication_secret', 'app_authentication_recovery_codes']);
        });

        Schema::table('lunar_staff', function (Blueprint $table) {
            $table->dropColumn('activated_at');
        });
    }
};
