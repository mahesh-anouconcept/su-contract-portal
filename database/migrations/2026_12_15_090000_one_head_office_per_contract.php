<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Task B3 review: one head office (an account with no parent) per contract, enforced by the database.
 * Deactivated (soft-deleted) accounts do not count, so a restore that would make a second head office
 * is refused by the database. No data is changed: this fails loudly if a contract already has two.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create unique index accounts_one_head_office_per_contract on accounts (contract_id) where parent_id is null and deleted_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists accounts_one_head_office_per_contract');
    }
};
