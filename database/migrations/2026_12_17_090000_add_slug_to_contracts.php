<?php

use App\Audit\AuditRow;
use App\Models\Contract;
use App\Support\ContractSlug;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clean URLs: each contract gets a unique, readable slug for staff web addresses. Existing rows are
 * back-filled from their names in id order (so the oldest contract keeps the plain name). The slug
 * is a derived label; the back-fill writes an audit row for every contract it fills (event `slug_backfilled`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('slug', 80)->nullable();
        });

        // Only contracts without a slug are filled, so running this again changes nothing.
        $used = DB::table('contracts')->whereNotNull('slug')->pluck('slug')->flip()->all();

        foreach (DB::table('contracts')->whereNull('slug')->orderBy('id')->get(['id', 'name']) as $row) {
            $slug = ContractSlug::make((string) $row->name, fn (string $candidate): bool => isset($used[$candidate]));
            $used[$slug] = true;

            // Each back-fill is written with its own audit row (old slug null, new slug), in one transaction.
            DB::transaction(function () use ($row, $slug): void {
                DB::table('contracts')->where('id', $row->id)->update(['slug' => $slug]);
                AuditRow::write(Contract::query()->findOrFail($row->id), 'slug_backfilled', null, ['slug' => null], ['slug' => $slug], (int) $row->id);
            });
        }

        Schema::table('contracts', function (Blueprint $table) {
            $table->string('slug', 80)->nullable(false)->change();
            $table->unique('slug');
        });

        // Lower-case words and digits joined by single hyphens, with at least one letter (never an old numeric id).
        DB::statement("alter table contracts add constraint contracts_slug_format check (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' and slug ~ '[a-z]')");
    }

    public function down(): void
    {
        DB::statement('alter table contracts drop constraint contracts_slug_format');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
    }
};
