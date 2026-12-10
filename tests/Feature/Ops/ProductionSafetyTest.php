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

it('is run by the release script before the site comes back up', function () {
    $script = file_get_contents(base_path('scripts/release.sh'));

    expect(strpos($script, 'ops:check-production'))->toBeLessThan(strpos($script, 'artisan up'));
});
