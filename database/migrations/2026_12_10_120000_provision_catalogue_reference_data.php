<?php

use App\Lunar\ReferenceData;
use Illuminate\Database\Migrations\Migration;

/*
 * Task 18: a fresh database gets the records the catalogue cannot work without (default language,
 * AUD, a product type, GST 10% in an Australian tax zone). Adds only what is missing; each record
 * is audited. Not reversed: these records may be in use by then.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ReferenceData)->provision();
    }
};
