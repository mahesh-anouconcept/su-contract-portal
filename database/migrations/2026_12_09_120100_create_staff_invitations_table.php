<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('lunar_staff')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('lunar_staff')->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement('create unique index staff_invitations_one_active on staff_invitations (staff_id) where used_at is null and revoked_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_invitations');
    }
};
