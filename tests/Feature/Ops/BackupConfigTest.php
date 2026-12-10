<?php

use App\Support\Ops\BackupNotifiable;
use Spatie\Backup\Tasks\Backup\FileSelection;

it('backs up only the media and invoice folders', function () {
    expect(config('backup.backup.source.files.include'))->toEqualCanonicalizing([
        storage_path('app/public'),
        storage_path('app/private/invoices'),
    ]);
});

it('excludes .env files and the code explicitly', function () {
    $excluded = config('backup.backup.source.files.exclude');

    expect($excluded)->toContain(base_path('.env'))
        ->toContain(base_path('.env.production'))
        ->toContain(base_path('app'))
        ->toContain(base_path('config'))
        ->toContain(base_path('vendor'));
});

it('never selects .env or code files, even if an include is widened to the project root', function () {
    $selected = FileSelection::create([base_path()])
        ->excludeFilesFrom(config('backup.backup.source.files.exclude'))
        ->selectedFiles();

    foreach ($selected as $path) {
        expect($path)->not->toStartWith(base_path('.env'))
            ->not->toStartWith(base_path('app/'))
            ->not->toStartWith(base_path('config/'))
            ->not->toStartWith(base_path('vendor/'));
    }
});

it('copies to the local disk and the R2 disk', function () {
    expect(config('backup.backup.destination.disks'))->toBe(['local', 'r2'])
        ->and(config('filesystems.disks.r2.driver'))->toBe('s3')
        ->and(config('filesystems.disks.r2.visibility'))->toBe('private');
});

it('takes the database dump from env and encrypts archives with a password from env', function () {
    $config = file_get_contents(config_path('backup.php'));

    expect($config)->toContain("env('BACKUP_DATABASE_CONNECTION'")
        ->toContain("env('BACKUP_ARCHIVE_PASSWORD')")
        ->and(config('backup.backup.encryption'))->toBe('default');
});

it('keeps 30 daily and 12 monthly backups', function () {
    expect(config('backup.cleanup.default_strategy.keep_daily_backups_for_days'))->toBe(30)
        ->and(config('backup.cleanup.default_strategy.keep_monthly_backups_for_months'))->toBe(12);
});

it('cleans only the local disk, because the R2 key is write-only', function () {
    expect(config('backup-local.backup.destination.disks'))->toBe(['local']);
});

it('emails backup failures and successes to the super admins, not a fixed address', function () {
    expect(config('backup.notifications.notifiable'))->toBe(BackupNotifiable::class);

    superAdmin(['email' => 'boss@example.com']);

    expect(app(BackupNotifiable::class)->routeNotificationForMail())->toContain('boss@example.com');
});
