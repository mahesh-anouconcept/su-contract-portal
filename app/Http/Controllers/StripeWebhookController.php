<?php

namespace App\Http\Controllers;

use App\Payments\StripeEventProcessor;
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
    public function __invoke(Request $request, StripeEventProcessor $processor): Response
    {
        $secret = config('services.stripe.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            // A server fault, not Stripe's: a 5xx makes Stripe retry once it is fixed.
            Log::critical('Stripe webhook refused: STRIPE_WEBHOOK_SECRET is not set.');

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
