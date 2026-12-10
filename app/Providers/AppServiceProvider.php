<?php

namespace App\Providers;

use App\Branding\SignInBrand;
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
        $this->app->scoped(SignInBrand::class);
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
