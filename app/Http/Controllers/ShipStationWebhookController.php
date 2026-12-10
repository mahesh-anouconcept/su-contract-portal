<?php

namespace App\Http\Controllers;

use App\Shipping\PollShipStation;
use App\Shipping\ShipStationSettings;
use Illuminate\Http\Response;

/**
 * ShipStation's webhook (V1 webhooks are unsigned). The secret token in the address is the only
 * credential, checked with hash_equals; a missing or wrong token is a 404, so the address does not
 * reveal that it exists. The request is throttled before it gets here (see routes/web.php). The body
 * is never read, including `resource_url`: the webhook only asks for a poll, and the poll reads from
 * ShipStation itself.
 */
class ShipStationWebhookController extends Controller
{
    public function __invoke(string $token, ShipStationSettings $settings): Response
    {
        $expected = $settings->webhookToken();

        abort_if($expected === null || ! hash_equals($expected, $token), 404);

        PollShipStation::dispatch();

        return response('', 204);
    }
}
