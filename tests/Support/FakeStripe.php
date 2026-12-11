<?php

namespace Tests\Support;

use Closure;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/**
 * Stands in for Stripe's HTTP transport, so no test ever reaches Stripe. It keeps payment intents
 * and refunds in memory, honours idempotency keys like Stripe does, and records every call.
 */
class FakeStripe implements ClientInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $intents = [];

    /** @var array<string, array<string, mixed>> */
    public array $refunds = [];

    /** @var list<array{method: string, path: string, params: array<string, mixed>, key: ?string}> */
    public array $calls = [];

    /** @var array<string, array{0: string, 1: int}> */
    private array $idempotent = [];

    /** The number the next fake id (payment intent or refund) is made from. A caller that keeps ids between runs may raise it. */
    public int $sequence = 0;

    /** Called after a refund is stored and before the answer is returned: throw here to simulate a crash after Stripe accepted it. */
    public ?Closure $afterRefundCreated = null;

    /** @var array<string, int> "POST /v1/refunds" => how many times to answer with a Stripe 500 */
    public array $failTimes = [];

    /** @var array<string, int> "POST /v1/refunds" => how many times to answer with a Stripe 400 (a refusal that retrying cannot fix) */
    public array $rejectTimes = [];

    /** @var array<string, int> "GET /v1/payment_intents/pi_1" => how many times to answer 400 parameter_invalid (not resource_missing) */
    public array $badParameterTimes = [];

    /** @var array<string, int> "POST /v1/refunds" => how many times to answer 429 */
    public array $rateLimitTimes = [];

    /** When set, GET /v1/balance answers 401 with this message (as Stripe does for a bad key). */
    public ?string $balanceRejectMessage = null;

    public string $nextRefundStatus = 'succeeded';

    public static function install(): self
    {
        $fake = new self;
        ApiRequestor::setHttpClient($fake);
        config()->set('services.stripe.secret', 'sk_test_fake');
        config()->set('services.stripe.webhook_secret', 'whsec_fake');
        app()->forgetInstance(StripeClient::class);

        return $fake;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function intent(string $id, int $amount, string $status = 'requires_payment_method', array $metadata = [], array $overrides = []): array
    {
        return $this->intents[$id] = [
            'id' => $id, 'object' => 'payment_intent', 'amount' => $amount, 'currency' => 'aud', 'status' => $status,
            'amount_received' => $status === 'succeeded' ? $amount : 0, 'client_secret' => $id.'_secret_x', 'metadata' => $metadata,
        ] + $overrides;
    }

    /** @return list<array{method: string, path: string, params: array<string, mixed>, key: ?string}> */
    public function callsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, fn (array $c) => $c['method'] === $method && $c['path'] === $path));
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $method = strtoupper($method);
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $query = [];
        parse_str((string) parse_url($absUrl, PHP_URL_QUERY), $query);
        $params = is_array($params) ? $params + $query : $query;

        $key = null;
        foreach ($headers as $header) {
            if (stripos($header, 'Idempotency-Key:') === 0) {
                $key = trim(substr($header, 16));
            }
        }

        $this->calls[] = compact('method', 'path', 'params', 'key');

        if (($this->failTimes["{$method} {$path}"] ?? 0) > 0) {
            $this->failTimes["{$method} {$path}"]--;

            return $this->error(500, 'api_error', 'Stripe is down.');
        }

        if (($this->badParameterTimes["{$method} {$path}"] ?? 0) > 0) {
            $this->badParameterTimes["{$method} {$path}"]--;

            return [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'parameter_invalid_empty', 'message' => 'Invalid parameter.']]), 400, []];
        }

        if (($this->rateLimitTimes["{$method} {$path}"] ?? 0) > 0) {
            $this->rateLimitTimes["{$method} {$path}"]--;

            return $this->error(429, 'invalid_request_error', 'Too many requests.');
        }

        if (($this->rejectTimes["{$method} {$path}"] ?? 0) > 0) {
            $this->rejectTimes["{$method} {$path}"]--;

            return $this->error(400, 'invalid_request_error', 'Charge already refunded.');
        }

        if ($method === 'POST' && $key !== null && isset($this->idempotent[$key])) {
            return [$this->idempotent[$key][0], $this->idempotent[$key][1], []];
        }

        [$body, $code] = $this->route($method, $path, $params);

        if ($method === 'POST' && $key !== null && $code < 500) {
            $this->idempotent[$key] = [$body, $code];
        }

        return [$body, $code, []];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: int}
     */
    private function route(string $method, string $path, array $params): array
    {
        if ($method === 'POST' && $path === '/v1/payment_intents') {
            $id = 'pi_fake'.(++$this->sequence);

            return $this->ok($this->intent($id, (int) $params['amount'], 'requires_payment_method', $params['metadata'] ?? []));
        }

        if (preg_match('#^/v1/payment_intents/(\w+)(/cancel)?$#', $path, $m)) {
            $intent = $this->intents[$m[1]] ?? null;
            if ($intent === null) {
                return $this->errorBody(404, 'invalid_request_error', 'No such payment_intent');
            }
            if ($method === 'POST' && ($m[2] ?? '') === '/cancel') {
                if ($intent['status'] === 'succeeded') {
                    return $this->errorBody(400, 'invalid_request_error', 'Already succeeded');
                }
                $this->intents[$m[1]]['status'] = 'canceled';
            } elseif ($method === 'POST') {
                $this->intents[$m[1]]['amount'] = (int) $params['amount'];
            }

            return $this->ok($this->intents[$m[1]]);
        }

        if ($method === 'POST' && $path === '/v1/refunds') {
            $id = 're_fake'.(++$this->sequence);
            $this->refunds[$id] = [
                'id' => $id, 'object' => 'refund', 'amount' => (int) $params['amount'], 'currency' => 'aud',
                'status' => $this->nextRefundStatus, 'payment_intent' => $params['payment_intent'], 'metadata' => $params['metadata'] ?? [],
            ];
            if ($this->afterRefundCreated !== null) {
                ($this->afterRefundCreated)($this->refunds[$id]);
            }

            return $this->ok($this->refunds[$id]);
        }

        if ($method === 'GET' && $path === '/v1/balance') {
            if ($this->balanceRejectMessage !== null) {
                return $this->errorBody(401, 'invalid_request_error', $this->balanceRejectMessage);
            }

            return $this->ok(['object' => 'balance', 'livemode' => false, 'available' => [], 'pending' => []]);
        }

        if ($method === 'GET' && $path === '/v1/refunds') {
            $data = array_values(array_filter($this->refunds, fn (array $r) => $r['payment_intent'] === ($params['payment_intent'] ?? null)));

            return $this->ok(['object' => 'list', 'data' => $data, 'has_more' => false, 'url' => '/v1/refunds']);
        }

        return $this->errorBody(404, 'invalid_request_error', "Unrecognized request {$method} {$path}");
    }

    /** @return array{0: string, 1: int} */
    private function ok(array $body): array
    {
        return [json_encode($body), 200];
    }

    /** @return array{0: string, 1: int} */
    private function errorBody(int $code, string $type, string $message): array
    {
        $error = ['type' => $type, 'message' => $message];
        if ($code === 404) {
            $error['code'] = 'resource_missing'; // as Stripe does for an id it does not know
        }

        return [json_encode(['error' => $error]), $code];
    }

    /** @return array{0: string, 1: int, 2: array<string, string>} */
    private function error(int $code, string $type, string $message): array
    {
        return [...$this->errorBody($code, $type, $message), []];
    }
}
