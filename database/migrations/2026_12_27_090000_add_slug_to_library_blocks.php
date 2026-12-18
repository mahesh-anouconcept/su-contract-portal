<?php

use App\Models\LibraryBlock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BP2b: a library component has a readable address (`/admin/contract-builder/components/{slug}`), never its id. The slug is set once, from the
 * name when the component is made, and does not change when it is renamed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->string('slug', 80)->nullable()->unique()->after('name');
        });

        foreach (DB::table('library_blocks')->orderBy('id')->get(['id', 'name']) as $row) {
            DB::table('library_blocks')->where('id', $row->id)->update(['slug' => LibraryBlock::freeSlug((string) $row->name)]);
        }

        Schema::table('library_blocks', function (Blueprint $table) {
            $table->string('slug', 80)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('library_blocks', function (Blueprint $table) {
            $table->dropColumn('slug');
        });
    }
};
