<?php

namespace App\Providers;

use App\Allowances\OrderLines;
use App\Auth\ClientAccess;
use App\Branding\SignInBrand;
use App\Health\FailedJobsCheck;
use App\Health\QueueBacklogCheck;
use App\Orders\CheckoutSessions;
use App\Orders\PlacedLines;
use App\Orders\SavedOrderLines;
use App\Payments\CancelsPaymentIntent;
use App\Payments\Ports\PayableOrders;
use App\Payments\SavedPayableOrders;
use App\Policies\ExportPolicy;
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
        // Task 13A's saved order lines serve both ports (12A's ledger and 12B's orders). Task 14's payment port is served by the saved orders too.
        $this->app->bind(OrderLines::class, SavedOrderLines::class);
        $this->app->bind(PlacedLines::class, SavedOrderLines::class);
        $this->app->bind(CheckoutSessions::class, CancelsPaymentIntent::class);
        $this->app->bind(PayableOrders::class, SavedPayableOrders::class);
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
