<?php

namespace Tests\Support;

use App\Orders\CheckoutSessions;
use RuntimeException;

/** A recording stand-in for Stripe's checkout sessions (task 14). */
final class FakeSessions implements CheckoutSessions
{
    /** @var list<int> */
    public static array $expired = [];

    public static bool $fail = false;

    /** @var array<int, string> order id => what Stripe says; anything else is "open" */
    public static array $status = [];

    public static function use(): void
    {
        self::$expired = [];
        self::$fail = false;
        self::$status = [];
        app()->bind(CheckoutSessions::class, self::class);
    }

    public function expire(int $orderId): void
    {
        if (self::$fail) {
            throw new RuntimeException('Stripe is down');
        }

        self::$expired[] = $orderId;
    }

    public function statusOf(int $orderId): string
    {
        return self::$status[$orderId] ?? 'open';
    }
}
