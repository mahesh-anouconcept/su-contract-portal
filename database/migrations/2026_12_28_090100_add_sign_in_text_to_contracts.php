<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* CB1: the heading and message on a contract's sign-in page. Plain text, set from the contract editor's Branding tab. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('brand_welcome_heading', 80)->nullable();
            $table->string('brand_welcome_message', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['brand_welcome_heading', 'brand_welcome_message']);
        });
    }
};
