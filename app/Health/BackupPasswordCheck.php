<?php

namespace App\Health;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/** Fails when BACKUP_ARCHIVE_PASSWORD is empty: backup archives would then sit unencrypted (ASVS 6.1.1). */
final class BackupPasswordCheck extends Check
{
    public function run(): Result
    {
        $password = config('backup.backup.password');

        return is_string($password) && $password !== ''
            ? Result::make()->ok('Backup archives are password protected.')
            : Result::make()->failed('BACKUP_ARCHIVE_PASSWORD is empty: backup archives are not encrypted.');
    }
}
