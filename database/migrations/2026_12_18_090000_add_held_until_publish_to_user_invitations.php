<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An invitation made before the contract's first publish is held: no email, no usable link, until publish releases it. */
    public function up(): void
    {
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->boolean('held_until_publish')->default(false)->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_invitations', fn (Blueprint $table) => $table->dropColumn('held_until_publish'));
    }
};
