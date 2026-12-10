<?php

namespace App\Providers;

use App\Health\FailedJobsCheck;
use App\Health\QueueBacklogCheck;
use App\Support\ContractContext;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ContractContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // NIST 800-63B: length and a breach check, no composition rules. The breach check sends only
        // the first 5 characters of the password's SHA-1 hash (k-anonymity), never the password.
        Password::defaults(fn (): Password => Password::min(12)->uncompromised());

        $this->registerHealthChecks();
    }

    /** Operations checks: cron, queue, failed jobs, disk, database, debug mode. */
    private function registerHealthChecks(): void
    {
        Health::checks([
            // Fails when the schedule heartbeat (run every minute by cron) is more than 3 minutes old.
            ScheduleCheck::new()->heartbeatMaxAgeInMinutes(3),
            QueueBacklogCheck::new(),
            FailedJobsCheck::new(),
            UsedDiskSpaceCheck::new()
                ->failWhenUsedSpaceIsAbovePercentage((int) config('ops.disk_used_max_percent')),
            DatabaseCheck::new(),
            DebugModeCheck::new()->if(app()->isProduction()),
        ]);
    }
}
