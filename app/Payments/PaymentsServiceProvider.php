<?php

namespace App\Payments;

use App\Payments\Ports\PaymentAlerts;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Stripe\StripeClient;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Tests replace Stripe's HTTP transport (see Tests\Support\FakeStripe), so they never call it.
        $this->app->singleton(StripeClient::class, function (): StripeClient {
            $secret = config('services.stripe.secret');

            if (! is_string($secret) || $secret === '') {
                throw new LogicException('STRIPE_SECRET is not set.');
            }

            return new StripeClient(['api_key' => $secret]);
        });

        $this->app->bindIf(PaymentAlerts::class, LogPaymentAlerts::class);
    }
}
