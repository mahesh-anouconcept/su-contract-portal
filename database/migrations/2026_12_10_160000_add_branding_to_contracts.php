<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 7: each contract's brand (display name, logo, colours) and the help contact shown in its
 * client panel. Colours are exactly #RRGGBB, enforced here as well as on the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('brand_name', 80)->nullable();
            $table->string('brand_primary', 7)->nullable();
            $table->string('brand_accent', 7)->nullable();
            $table->string('brand_logo_path', 100)->nullable();
            $table->string('help_name', 80)->nullable();
            $table->string('help_email', 120)->nullable();
            $table->string('help_phone', 30)->nullable();
        });

        DB::statement("alter table contracts add constraint contracts_brand_colours_hex check ((brand_primary is null or brand_primary ~ '^#[0-9A-Fa-f]{6}$') and (brand_accent is null or brand_accent ~ '^#[0-9A-Fa-f]{6}$'))");
        DB::statement("alter table contracts add constraint contracts_brand_logo_path_safe check (brand_logo_path is null or brand_logo_path ~ '^brand/[0-9a-f]{40}\\.png$')");
    }

    public function down(): void
    {
        DB::statement('alter table contracts drop constraint contracts_brand_logo_path_safe');
        DB::statement('alter table contracts drop constraint contracts_brand_colours_hex');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['brand_name', 'brand_primary', 'brand_accent', 'brand_logo_path', 'help_name', 'help_email', 'help_phone']);
        });
    }
};
