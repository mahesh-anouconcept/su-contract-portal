<?php

namespace App\Payments;

use App\Payments\Ports\PaymentAlerts;
use App\Settings\Integrations;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Stripe\StripeClient;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Tests replace Stripe's HTTP transport (see Tests\Support\FakeStripe), so they never call it.
        // Scoped and lazy: the key is read when the client is first needed in a request or job, so a key saved in the staff panel applies from then on.
        $this->app->scoped(StripeClient::class, function ($app): StripeClient {
            $secret = $app->make(Integrations::class)->get('stripe.secret_key');

            if ($secret === null) {
                throw new LogicException('The Stripe secret key is not set.');
            }

            // Live Stripe is read-only outside production (AGENTS.md rule 9): only test keys, whatever their source.
            if (! $app->environment('production') && ! str_starts_with($secret, 'sk_test_') && ! str_starts_with($secret, 'rk_test_')) {
                throw new LogicException('Only a Stripe test key may be used outside production.');
            }

            return new StripeClient(['api_key' => $secret]);
        });

        $this->app->bindIf(PaymentAlerts::class, MailPaymentAlerts::class);
    }
}
