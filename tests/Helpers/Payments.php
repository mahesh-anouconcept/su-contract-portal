<?php

use App\Models\Membership;
use App\Support\ContractContext;
use Tests\Support\FakeStripe;
use Tests\Support\StubOrderLines;

/** Task 14: Stripe's transport is replaced for the test, so no call ever reaches Stripe. */
function fakeStripe(): FakeStripe
{
    return FakeStripe::install();
}

/**
 * A Stripe event body with a valid signature for the test webhook secret.
 *
 * @param  array<string, mixed>  $object
 * @return array{0: string, 1: array<string, string>} the raw body and its headers
 */
function signedStripeEvent(string $type, array $object, string $eventId = 'evt_test_1', ?string $secret = null, ?int $timestamp = null, bool $livemode = false): array
{
    $payload = json_encode([
        'id' => $eventId, 'object' => 'event', 'api_version' => '2025-01-01', 'created' => time(),
        'type' => $type, 'data' => ['object' => $object], 'livemode' => $livemode,
    ], JSON_THROW_ON_ERROR);
    $t = $timestamp ?? time();
    $signature = hash_hmac('sha256', "{$t}.{$payload}", $secret ?? 'whsec_fake');

    return [$payload, ['Stripe-Signature' => "t={$t},v1={$signature}", 'Content-Type' => 'application/json']];
}

/** Task 14: a Lunar order pinned in the contract (refund requests need a real order of their contract). Returns its id. */
/**
 * A real order line (employee-paid, $10,000.00) for refund tests, one per order and key, in the
 * current contract. Refund requests are tied to real lines by the database.
 */
function refundLine(int $orderId, int $key): int
{
    static $made = [];

    return $made["{$orderId}:{$key}"] ??= (function () use ($orderId): int {
        $contractId = app(ContractContext::class)->id();
        $member = Membership::query()->where('contract_id', $contractId)->orderBy('id')->firstOrFail();

        return StubOrderLines::line($contractId, $member->id, contractProduct(), 1, ['payer' => 'employee', 'unit_cents' => 1000000], $orderId);
    })();
}
