<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BP2a: a library block saved from a ready-made card remembers which ready-made component it
 * extends (a ComponentCatalogue key). Null for a block of the library's own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->string('component', 40)->nullable()->after('icon');
        });
    }

    public function down(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->dropColumn('component');
        });
    }
};
