<?php

namespace App\Providers;

use App\Allowances\OrderLines;
use App\Orders\CardPayments;
use App\Orders\CheckoutSessions;
use App\Orders\NoCardPayments;
use App\Orders\NoCheckoutSessions;
use App\Orders\SavedOrderLines;
use App\Orders\PlacedLines;
use App\Support\ContractContext;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ContractContext::class);
        // Task 13A's saved order lines serve both ports (12A's ledger and 12B's orders). Task 14 binds CheckoutSessions.
        $this->app->bind(OrderLines::class, SavedOrderLines::class);
        $this->app->bind(PlacedLines::class, SavedOrderLines::class);
        $this->app->bind(CheckoutSessions::class, NoCheckoutSessions::class);
        $this->app->bind(CardPayments::class, NoCardPayments::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // NIST 800-63B: length and a breach check, no composition rules. The breach check sends only
        // the first 5 characters of the password's SHA-1 hash (k-anonymity), never the password.
        Password::defaults(fn (): Password => Password::min(12)->uncompromised());
    }
}
