<?php

namespace App\Providers;

use App\Audit\RowLock;
use App\Auth\ClientAccess;
use App\Branding\SignInBrand;
use App\Health\BackupPasswordCheck;
use App\Health\FailedJobsCheck;
use App\Health\QueueBacklogCheck;
use App\Orders\OrderingWindow;
use App\Policies\ExportPolicy;
use App\Rules\WithinBcryptLimit;
use App\Security\SecurityListeners;
use App\Support\CanonicalUrl;
use App\Support\ContractContext;
use App\Support\FeatureManifests;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Facades\Gate;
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
        $this->app->singleton(FeatureManifests::class, fn (): FeatureManifests => FeatureManifests::fromDirectory(app_path('Features')));
        $this->app->scoped(ContractContext::class);
        $this->app->scoped(ClientAccess::class);
        $this->app->scoped(OrderingWindow::class);
        // Each feature binds its own ports in its manifest (app/Features, key `bindings`).
        foreach ($this->app->make(FeatureManifests::class)->bindings() as $port => $service) {
            $this->app->bind($port, $service);
        }

        $this->app->scoped(SignInBrand::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // NIST 800-63B: length and a breach check, no composition rules. The breach check sends only
        // the first 5 characters of the password's SHA-1 hash (k-anonymity), never the password.
        Gate::policy(Export::class, ExportPolicy::class);
        Password::defaults(fn (): Password => Password::min(12)->uncompromised()->rules([new WithinBcryptLimit]));

        SecurityListeners::register();
        RowLock::register();

        // Local and testing keep the request's own host (Herd, test clients).
        if (! $this->app->environment(['local', 'testing'])) {
            CanonicalUrl::apply();
        }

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
            BackupPasswordCheck::new()->if(app()->isProduction()),
        ]);
    }
}
