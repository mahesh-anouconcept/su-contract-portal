<?php

namespace App\Payments;

/**
 * Stripe idempotency keys, prefixed with the app environment so a staging database and a
 * production database sharing one Stripe account can never collide on "refund-request-1".
 */
final class IdempotencyKey
{
    public static function for(string $key): string
    {
        return config('app.env').'-'.$key;
    }
}
