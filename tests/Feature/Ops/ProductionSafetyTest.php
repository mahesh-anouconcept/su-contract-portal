<?php

it('fails when debug mode is on', function () {
    config(['app.debug' => true, 'boost.enabled' => false, 'backup.backup.password' => 'secret']);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('APP_DEBUG is true')
        ->assertFailed();
});

it('fails when Boost is enabled', function () {
    config(['app.debug' => false, 'boost.enabled' => true, 'backup.backup.password' => 'secret']);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('BOOST_ENABLED is true')
        ->assertFailed();
});

it('flags dev packages when they are installed (always true under test)', function () {
    config(['app.debug' => false, 'boost.enabled' => false, 'backup.backup.password' => 'secret']);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('Dev package present')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('BOOST_ENABLED')
        ->assertFailed();
});

it('fails when backups would be unencrypted', function () {
    config(['app.debug' => false, 'boost.enabled' => false, 'backup.backup.password' => '']);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('BACKUP_ARCHIVE_PASSWORD is empty')
        ->assertFailed();
});

it('stops the release when no database backup is configured, unless a Neon branch is confirmed', function () {
    config(['backup.backup.source.databases' => []]);
    putenv('NEON_BRANCH_CONFIRMED');

    $this->artisan('ops:check-backup-plan')->expectsOutputToContain('No database backup')->assertFailed();

    putenv('NEON_BRANCH_CONFIRMED=1');
    $this->artisan('ops:check-backup-plan')->assertSuccessful();
    putenv('NEON_BRANCH_CONFIRMED');

    config(['backup.backup.source.databases' => ['pgsql']]);
    $this->artisan('ops:check-backup-plan')->assertSuccessful();
});

it('takes the backup before any code changes, and checks the backup plan before migrating', function () {
    $script = file_get_contents(base_path('scripts/release.sh'));

    expect($script)->toContain('BACKUP_CONFIRMED')
        ->and(strpos($script, 'ops:check-backup-plan'))->toBeLessThan(strpos($script, 'backup:run'))
        ->and(strrpos($script, 'ops:check-backup-plan'))->toBeLessThan(strpos($script, 'artisan migrate'));
});

it('seeds the staff roles right after migrating, so new permissions reach super_admin', function () {
    $script = file_get_contents(base_path('scripts/release.sh'));

    expect(strpos($script, 'artisan staff:seed-roles'))->toBeGreaterThan(strpos($script, 'artisan migrate'))
        ->and(strpos($script, 'artisan staff:seed-roles'))->toBeLessThan(strpos($script, 'artisan config:cache'));
});

it('is run by the release script before the site comes back up', function () {
    $script = file_get_contents(base_path('scripts/release.sh'));

    expect(strpos($script, 'ops:check-production'))->toBeLessThan(strpos($script, 'artisan up'));
});

it('fails in production when mail would go to the log or array driver', function (string $mailer) {
    $this->app->detectEnvironment(fn () => 'production');
    config(['app.debug' => false, 'boost.enabled' => false, 'backup.backup.password' => 'secret', 'mail.default' => $mailer]);

    $this->artisan('ops:check-production')->expectsOutputToContain('MAIL_MAILER')->assertFailed();
})->with(['log', 'array']);

it('does not refuse a real mail driver for the mail check', function () {
    $this->app->detectEnvironment(fn () => 'production');
    config(['app.debug' => false, 'boost.enabled' => false, 'backup.backup.password' => 'secret', 'mail.default' => 'smtp']);

    $this->artisan('ops:check-production')->doesntExpectOutputToContain('MAIL_MAILER')->assertFailed();
});

it('keeps old backups by age only, so nothing younger than the 30-day R2 lock is deleted', function () {
    expect(config('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than'))->toBeNull()
        ->and(config('backup.cleanup.default_strategy.keep_all_backups_for_days'))->toBeGreaterThanOrEqual(30);
});
