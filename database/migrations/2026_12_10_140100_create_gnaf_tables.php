<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 12D: address suggestions from G-NAF, the national address file (open government data),
 * held in our own database and reloaded quarterly by `gnaf:import`. Public reference data only:
 * no contract or personal data lives here.
 *
 * - gnaf_addresses: one row per current principal address, ready to show, with a normalised
 *   search key. The key uses the "C" collation so its plain b-tree index serves prefix searches.
 * - gnaf_suburbs: every suburb, state and postcode combination, to check typed addresses.
 * - gnaf_street_types: full street type words and their abbreviations (STREET → ST).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gnaf_addresses', function (Blueprint $table) {
            $table->string('gnaf_pid', 20)->primary();
            $table->string('line_one', 150);
            $table->string('suburb', 60);
            $table->string('state', 3);
            $table->char('postcode', 4);
            $table->string('search_key', 250)->collation('C')->index();
        });

        Schema::create('gnaf_suburbs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('state', 3);
            $table->char('postcode', 4);

            $table->unique(['name', 'state', 'postcode']);
        });

        Schema::create('gnaf_street_types', function (Blueprint $table) {
            $table->string('code', 40)->primary();
            $table->string('abbreviation', 20);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gnaf_street_types');
        Schema::dropIfExists('gnaf_suburbs');
        Schema::dropIfExists('gnaf_addresses');
    }
};
