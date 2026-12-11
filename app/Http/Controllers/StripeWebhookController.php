<?php

namespace App\Http\Controllers;

use App\Payments\StripeEventProcessor;
use App\Security\SecurityAlerts;
use App\Settings\Integrations;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\Webhook;

/**
 * Stripe's webhook. CSRF-exempt (Stripe has no token): the signature over the raw body is the
 * only credential. Anything unsigned, wrongly signed or too old is refused before it is read.
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeEventProcessor $processor, Integrations $integrations): Response
    {
        $secret = $integrations->get('stripe.webhook_secret');

        if ($secret === null) {
            // A server fault, not Stripe's: a 5xx makes Stripe retry once it is fixed.
            Log::critical('Stripe webhook refused: the Stripe webhook secret is not set.');
            SecurityAlerts::raise('stripe-webhook-secret-missing', 'The Stripe webhook secret is not set', ['Stripe webhooks are being refused until a super admin saves the webhook secret in the integrations panel.']);

            return response('', 500);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response('', 400);
        }

        $processor->handle($event);

        return response('', 200);
    }
}
