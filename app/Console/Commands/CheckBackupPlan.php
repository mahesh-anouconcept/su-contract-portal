<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Release gate: a release must never migrate the database without a database backup.
 * Passes when a database dump is configured, or when a Neon branch was taken and the operator
 * set NEON_BRANCH_CONFIRMED=1 for this run.
 */
#[Signature('ops:check-backup-plan')]
#[Description('Fail unless a database backup is configured or a Neon branch is confirmed')]
final class CheckBackupPlan extends Command
{
    public function handle(): int
    {
        if (config('backup.backup.source.databases') !== []) {
            $this->info('Database dump is configured.');

            return self::SUCCESS;
        }

        if (getenv('NEON_BRANCH_CONFIRMED') === '1') {
            $this->info('No database dump: Neon branch confirmed by the operator.');

            return self::SUCCESS;
        }

        $this->error('No database backup configured. Take a Neon branch, then run with NEON_BRANCH_CONFIRMED=1.');

        return self::FAILURE;
    }
}
