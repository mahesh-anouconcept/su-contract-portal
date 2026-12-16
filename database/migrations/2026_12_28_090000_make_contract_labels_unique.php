<?php

use App\Models\Contract;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * CB1: the contract's internal label (contracts.name) is unique, ignoring case and spaces, because one client may hold two
 * contracts and staff tell them apart by it. Labels are trimmed; a duplicate keeps its place in id order and the later ones
 * become "Label (2)", "Label (3)". Each rename goes through Eloquent, so it is audited. Archived contracts keep their label.
 * The MySQL fallback has no expression index: it relies on the application check and a case-insensitive collation.
 */
return new class extends Migration
{
    public function up(): void
    {
        $taken = [];

        foreach (Contract::query()->orderBy('id')->get() as $contract) {
            $base = trim((string) preg_replace('/\s+/', ' ', $contract->name));
            $label = $base;

            for ($n = 2; isset($taken[mb_strtolower($label)]); $n++) {
                $label = "{$base} ({$n})";
            }

            $taken[mb_strtolower($label)] = true;

            if ($label !== $contract->name) {
                $contract->forceFill(['name' => $label])->save();
            }
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create unique index contracts_name_lower_unique on contracts (lower(name))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('drop index if exists contracts_name_lower_unique');
        }
    }
};
