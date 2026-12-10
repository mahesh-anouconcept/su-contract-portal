<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Release gate. Fails when debug mode is on, Boost is enabled, backups are unencrypted, mail goes to the log or dev packages are installed.
 * The release script runs it before `php artisan up`. Reads config (not env), so it still works
 * after config:cache.
 */
#[Signature('ops:check-production')]
#[Description('Fail if debug mode, Boost or dev packages are present (run before going live)')]
final class CheckProductionSafety extends Command
{
    /** Classes that only exist when dev packages are installed. */
    private const DEV_ONLY_CLASSES = [
        'Laravel\Boost\BoostServiceProvider',
        'Pest\Kernel',
        'Larastan\Larastan\Support\ConfigParser',
    ];

    public function handle(): int
    {
        $problems = [];

        if (config('app.debug') === true) {
            $problems[] = 'APP_DEBUG is true. Set APP_DEBUG=false.';
        }

        if (config('boost.enabled') === true) {
            $problems[] = 'BOOST_ENABLED is true. Set BOOST_ENABLED=false.';
        }

        if (blank(config('backup.backup.password'))) {
            $problems[] = 'BACKUP_ARCHIVE_PASSWORD is empty. Backups would be unencrypted.';
        }

        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            $problems[] = 'MAIL_MAILER is log or array. Alert emails would go nowhere. Set a real mail driver.';
        }

        foreach (self::DEV_ONLY_CLASSES as $class) {
            if (class_exists($class)) {
                $problems[] = "Dev package present ({$class}). Run composer install --no-dev.";
            }
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems === []) {
            $this->info('Production safety check passed.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
